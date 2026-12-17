<?php

namespace App\Services\Verification;

use App\Models\PostVerification;
use App\Models\TaskSubmission;
use App\Models\User;
use App\Notifications\TaskRewardNotice;
use App\Services\Audit\AuditLogger;
use App\Services\Social\InstagramGraphClient;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Watches every Instagram post a task was done with, from the moment it is
 * confirmed until the end of the task duration (the final check of
 * `retention:release` then pays or refunds the reward).
 *
 * Every few hours (verification.instagram.monitor_every_hours, default 6)
 * the post is read through the official Instagram API and compared with the
 * last check:
 *
 *   live → edited      caption changed
 *   live → deleted     post deleted or archived
 *   deleted → live     post is back (unarchived)
 *   → unreachable      the API cannot be read (connection expired, Meta down)
 *
 * Each change notifies the contributor, the business that ordered the task
 * (in-app) and Admin / Super Admin (staff notification bell, via the audit
 * log). Checks that find nothing new only update last_monitored_at.
 *
 * Money is not moved here: a deleted post can still come back (archived
 * posts can be restored), so the final check at the end of the duration
 * decides the reward, as before.
 */
class InstagramPostMonitor
{
    /** Checks in a row that could not read the post before people are told. */
    private const UNREACHABLE_AFTER = 2;

    public function __construct(private InstagramGraphClient $instagram, private PostVerificationService $posts)
    {
    }

    /** Submissions whose post is still being watched and is due for a check. */
    public function due(): Builder
    {
        $every = max(1, (int) config('verification.instagram.monitor_every_hours', 6));

        return TaskSubmission::query()
            ->whereNotNull('platform_media_id')
            ->where('platform_media_id', 'not like', 'yt-sub:%')
            ->whereNotIn('status', ['rejected'])
            // Stop once the final check has paid or refunded the reward.
            ->where(fn ($q) => $q->whereNull('reward_status')->orWhereIn('reward_status', ['pending_duration', 'reverification_required']))
            // Stop at the end of the duration (the final check takes over).
            ->where(fn ($q) => $q->whereNull('final_check_due_at')->orWhere('final_check_due_at', '>', now()))
            // Small slack so a scheduler tick a few minutes early still counts.
            ->where(fn ($q) => $q->whereNull('last_monitored_at')->orWhere('last_monitored_at', '<=', now()->subHours($every)->addMinutes(10)))
            ->orderBy('last_monitored_at')
            ->orderBy('id');
    }

    /** @return array{checked: int, live: int, edited: int, deleted: int, restored: int, unreachable: int} */
    public function run(int $limit = 500): array
    {
        $stats = ['checked' => 0, 'live' => 0, 'edited' => 0, 'deleted' => 0, 'restored' => 0, 'unreachable' => 0];
        foreach ($this->due()->limit($limit)->get() as $submission) {
            try {
                $result = $this->check($submission);
                $stats['checked']++;
                $stats[$result] = ($stats[$result] ?? 0) + 1;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $stats;
    }

    /**
     * Read the post once and record what changed.
     * Returns live | edited | deleted | restored | unreachable.
     */
    public function check(TaskSubmission $submission): string
    {
        $submission = $submission->fresh(['task.campaign.business', 'user', 'assignment']);
        $previous = $submission->post_status;

        $channel = $this->instagram->channelFor($submission->user_id);
        $res = ['outcome' => 'not_connected', 'post' => null, 'error' => 'Instagram account disconnected.'];
        if ($channel) {
            $res = $this->instagram->media($channel, (string) $submission->platform_media_id);
            // "Not found" by id is confirmed against the account's post list first.
            if ($res['outcome'] === 'not_found' && $submission->platform_post_url) {
                $res = $this->instagram->findByPermalink($channel, $submission->platform_post_url);
            }
        }

        $now = now();
        $base = ['last_monitored_at' => $now];

        if ($res['outcome'] === 'ok') {
            $caption = (string) ($res['post']['caption'] ?? '');
            $known = $submission->post_caption;
            $changed = $known !== null && $this->normalise($known) !== $this->normalise($caption);

            // An edited post stays "edited" until the next change.
            $status = match (true) {
                $previous === 'deleted' => 'restored',
                $changed => 'edited',
                $previous === 'edited' => 'edited',
                default => 'live',
            };

            $submission->forceFill($base + [
                'post_caption' => $caption,
                'post_status' => $status === 'restored' ? 'live' : $status,
                'monitor_failures' => 0,
                'post_status_changed_at' => ($status === 'restored' || $changed || $previous !== $status) ? $now : $submission->post_status_changed_at,
            ])->saveQuietly();

            if ($status === 'restored') {
                $this->record($submission, 'verified', 'Post is back on Instagram.', $res);
                $this->announce($submission, 'restored', $caption);

                return 'restored';
            }
            if ($changed) {
                $required = $this->requiredText($submission);
                $score = $required ? $this->posts->captionScore($caption, $required) : null;
                $stillOk = $score === null || $score >= (int) config('verification.instagram.min_caption_match', 60);
                $this->record($submission, $stillOk ? 'verified' : 'failed',
                    'Caption was edited on Instagram' . ($score !== null ? " ({$score}% of the required text)" : '') . '.', $res);
                $this->announce($submission, 'edited', $caption, $stillOk, $score);

                return 'edited';
            }
            if ($previous === null || $previous === 'unreachable') {
                $this->record($submission, 'verified', 'Post is live on Instagram.', $res);
            }

            return 'live';
        }

        if ($res['outcome'] === 'not_found') {
            $submission->forceFill($base + ['monitor_failures' => 0] + ($previous === 'deleted' ? [] : [
                'post_status' => 'deleted',
                'post_status_changed_at' => $now,
            ]))->saveQuietly();

            if ($previous !== 'deleted') {
                $this->record($submission, 'failed', 'Post was deleted or archived on Instagram.', $res);
                $this->announce($submission, 'deleted');
            }

            return 'deleted';
        }

        // Could not read it (token expired, Meta down, account disconnected).
        $failures = $submission->monitor_failures + 1;
        $fill = $base + ['monitor_failures' => $failures];
        $tellNow = $failures === self::UNREACHABLE_AFTER && $previous !== 'deleted';
        if ($tellNow) {
            $fill += ['post_status' => 'unreachable', 'post_status_changed_at' => $now];
        }
        $submission->forceFill($fill)->saveQuietly();

        if ($tellNow) {
            $this->record($submission, 'inconclusive', 'Could not read the post: ' . ($res['error'] ?? $res['outcome']) . '.', $res);
            $this->announce($submission, 'unreachable', null, null, null, $res['outcome']);
        }

        return 'unreachable';
    }

    /**
     * First status of a post published from eBizEarn (or confirmed by the
     * initial check): starts the watch and tells everyone.
     */
    public function started(TaskSubmission $submission, string $caption): void
    {
        $submission->forceFill([
            'post_caption' => $caption,
            'post_status' => 'live',
            'post_status_changed_at' => now(),
            'last_monitored_at' => now(),
            'monitor_failures' => 0,
        ])->saveQuietly();
    }

    // ------------------------------------------------------------------

    /**
     * Tell the contributor, the business that ordered the task and staff.
     */
    public function announce(TaskSubmission $submission, string $event, ?string $caption = null, ?bool $stillOk = null, ?int $score = null, ?string $why = null): void
    {
        $task = $submission->task;
        $title = (string) $task?->title;
        $who = (string) ($submission->user?->name ?? 'A contributor');
        $url = $submission->platform_post_url;
        $ends = $submission->final_check_due_at?->toDayDateTimeString();

        [$cTitle, $cBody, $bTitle, $bBody] = match ($event) {
            'published' => [
                'Posted on Instagram',
                "Your post for \"{$title}\" is live on Instagram. Keep it up" . ($ends ? " until {$ends}" : ' for the whole task duration') . ' — we check it every ' . $this->every() . ' hours.',
                'New Instagram post for your task',
                "{$who} posted \"{$title}\" on Instagram.",
            ],
            'edited' => [
                'Your Instagram post was edited',
                "The caption of your post for \"{$title}\" changed." . ($stillOk === false ? " It no longer has the required text ({$score}%) — put it back or the reward will be cancelled at the final check." : ' It still meets the task.'),
                'Contributor edited their post',
                "{$who} edited the Instagram post for \"{$title}\"." . ($stillOk === false ? " The required text is missing now ({$score}%)." : ' It still meets the task.'),
            ],
            'deleted' => [
                'Your Instagram post was removed',
                "Your post for \"{$title}\" is no longer on Instagram. Restore it before the end of the task duration, or the reward goes back to the business.",
                'Contributor deleted their post',
                "{$who}'s Instagram post for \"{$title}\" was deleted or archived. If it is not restored, the reward comes back to you at the final check.",
            ],
            'restored' => [
                'Your Instagram post is back',
                "Your post for \"{$title}\" is live on Instagram again.",
                'Post restored',
                "{$who}'s Instagram post for \"{$title}\" is live again.",
            ],
            default => [
                'We cannot check your Instagram post',
                "We could not read your post for \"{$title}\"" . ($why === 'token_invalid' || $why === 'not_connected' ? ' — reconnect Instagram in your profile.' : '. We will keep trying.'),
                'Post check delayed',
                "We could not read {$who}'s Instagram post for \"{$title}\" right now. We will keep trying.",
            ],
        };

        $kind = 'post_' . $event;
        $extra = ['submission_id' => $submission->id, 'post_url' => $url, 'post_status' => $event];

        $submission->user?->notify(new TaskRewardNotice($kind, $cTitle, $cBody,
            $event === 'unreachable' && in_array($why, ['token_invalid', 'not_connected'], true) ? '/app/profile?tab=socials' : '/app/task-history/' . $submission->assignment_id, $extra));
        $this->businessOwner($submission)?->notify(new TaskRewardNotice($kind, $bTitle, $bBody, '/business/submissions', $extra));

        // Admin / Super Admin bell. The contributor is the actor (it is their
        // post); "detected_by" says the system noticed it.
        AuditLogger::log($submission->user, 'submission.post_' . $event, TaskSubmission::class, $submission->id, array_filter([
            'task' => $title,
            'post_url' => $url,
            'detected_by' => $event === 'published' ? null : 'system',
            'caption_score' => $score,
            'still_meets_task' => $stillOk,
            'reason' => $why,
            'caption' => $caption !== null ? mb_substr($caption, 0, 300) : null,
        ], fn ($v) => $v !== null));
    }

    private function record(TaskSubmission $submission, string $outcome, string $reason, array $res): void
    {
        $post = $res['post'] ?? null;
        PostVerification::create([
            'submission_id' => $submission->id,
            'stage' => 'monitor',
            'outcome' => $outcome,
            'reason' => mb_substr($reason, 0, 500),
            'api_checks_json' => ['outcome' => $res['outcome'], 'error' => $res['error'] ?? null, 'post_found' => $res['outcome'] === 'ok'],
            'api_meta_json' => $post ? array_intersect_key($post, array_flip(['id', 'permalink', 'timestamp', 'username', 'media_type', 'caption'])) : null,
            'checked_at' => now(),
        ]);
    }

    private function requiredText(TaskSubmission $submission): ?string
    {
        $text = trim((string) ($submission->assignment?->content ?: $submission->task?->campaign?->generated_content));

        return $text !== '' ? $text : null;
    }

    private function normalise(string $caption): string
    {
        return trim(preg_replace('/\s+/u', ' ', $caption));
    }

    private function every(): int
    {
        return max(1, (int) config('verification.instagram.monitor_every_hours', 6));
    }

    private function businessOwner(TaskSubmission $submission): ?User
    {
        $id = $submission->funding_user_id ?: $submission->task?->campaign?->business?->owner_id;

        return $id ? User::find($id) : null;
    }
}
