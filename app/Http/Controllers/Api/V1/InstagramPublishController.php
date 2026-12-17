<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\CampaignMedia;
use App\Models\SocialChannel;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskSubmission;
use App\Services\AI\ContentSafety;
use App\Services\Social\InstagramGraphClient;
use App\Services\Verification\InstagramPostMonitor;
use App\Services\Verification\PostVerificationService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * "Post to Instagram" on the task page.
 *
 * The contributor writes / keeps the caption, picks the campaign photos or
 * videos (or uploads their own), and eBizEarn publishes the post on their
 * connected Instagram professional account through the official Instagram
 * Content Publishing API. The post's link then becomes the proof
 * automatically, and:
 *
 *  - the contributor, the business that ordered the task and Admin / Super
 *    Admin are notified that it was posted;
 *  - the usual automatic check confirms it (right account, required text);
 *  - InstagramPostMonitor re-reads it every 6 hours until the end of the
 *    task duration and notifies everyone when it is edited or deleted.
 *
 * Needs IG_PUBLISH_ENABLED=true and the instagram_business_content_publish
 * permission (Meta App Review) granted by the contributor.
 */
class InstagramPublishController extends TaskController
{
    private const MAX_IMAGE_KB = 8 * 1024;      // Instagram: 8 MB per photo
    private const MAX_VIDEO_KB = 100 * 1024;    // Kept in step with campaign uploads
    private const MAX_CAPTION = 2200;           // Instagram limit
    private const MAX_HASHTAGS = 30;            // Instagram limit

    /** GET /tasks/{id}/instagram — can this contributor publish this task from here? */
    public function status(Request $request, string $id, InstagramGraphClient $instagram): JsonResponse
    {
        $task = Task::with('campaign')->whereKeyOrUuid($id)->firstOrFail();
        $channel = $instagram->channelFor($request->user()->id)
            ?? SocialChannel::where('user_id', $request->user()->id)->where('platform', 'instagram')->first();

        return response()->json(['success' => true, 'data' => [
            'enabled' => (bool) config('verification.instagram.publish_enabled'),
            'is_instagram_task' => $this->isInstagramTask($task),
            'connected' => (bool) ($channel && $channel->connected_via === 'oauth'),
            'can_publish' => (bool) $channel?->can_publish,
            'account' => $channel ? ($channel->oauth_username ?: $channel->handle) : null,
            'connection_health' => $channel?->connection_health,
            'monitor_every_hours' => max(1, (int) config('verification.instagram.monitor_every_hours', 6)),
        ]]);
    }

    /** POST /tasks/{id}/instagram/publish (multipart) */
    public function publish(
        Request $request,
        string $id,
        InstagramGraphClient $instagram,
        ContentSafety $safety,
        InstagramPostMonitor $monitor,
        PostVerificationService $posts,
    ): JsonResponse {
        $user = $request->user();

        if (!config('verification.instagram.publish_enabled')) {
            return $this->fail('Posting to Instagram from eBizEarn is not switched on yet.', 403, 'publish_disabled');
        }
        if ($lock = $this->kycLockResponse($user)) {
            return response()->json($lock, 403);
        }

        $task = Task::with(['campaign', 'taskType'])->whereKeyOrUuid($id)->firstOrFail();
        if (!$this->isInstagramTask($task)) {
            return $this->fail('This task is not an Instagram task.', 422, 'not_instagram');
        }
        if ($task->status !== 'available') {
            return $this->fail('This task is not currently accepting submissions.', 409);
        }
        if (TaskSubmission::where('task_id', $task->id)->where('user_id', $user->id)->exists()) {
            return $this->fail('You have already submitted this task.', 409, 'already_submitted');
        }

        $validator = Validator::make($request->all(), [
            'caption' => 'required|string|max:' . self::MAX_CAPTION,
            'media_ids' => 'nullable|array|max:10',
            'media_ids.*' => 'integer',
            'include_content_image' => 'nullable|boolean',
            'files' => 'nullable|array|max:10',
            'files.*' => 'file|mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/quicktime|max:' . self::MAX_VIDEO_KB,
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $caption = trim((string) $request->input('caption'));
        if (preg_match_all('/(^|\s)#[\p{L}\p{N}_]+/u', $caption) > self::MAX_HASHTAGS) {
            return $this->fail('Instagram allows at most ' . self::MAX_HASHTAGS . ' hashtags in a caption.', 422);
        }
        // Posted publicly under the campaign's name: nothing offensive.
        $safe = $safety->check($caption);
        if (!$safe['ok']) {
            return $this->fail('This caption cannot be posted. ' . $safe['reason'], 422, 'unsafe_caption');
        }

        $channel = $instagram->channelFor($user->id);
        if (!$channel || !$channel->can_publish) {
            return $this->fail('Connect your Instagram professional account (and allow posting) in Profile → Social accounts first.', 409, 'instagram_not_connected');
        }

        // One publish per contributor and task at a time (double clicks).
        $lock = Cache::lock("ig-publish:{$task->id}:{$user->id}", 300);
        if (!$lock->get()) {
            return $this->fail('Your post is already being published. Please wait.', 409, 'in_progress');
        }

        $stored = [];
        try {
            [$items, $stored, $error] = $this->collectMedia($request, $task);
            if ($error) {
                $this->deleteStored($stored);

                return $this->fail($error, 422, 'media');
            }

            $assignment = TaskAssignment::where('task_id', $task->id)->where('user_id', $user->id)
                ->whereIn('status', ['in_progress', 'reserved'])->first();
            if (!$assignment) {
                try {
                    $assignment = $this->reserveSlot($task, $user);
                } catch (Exception $e) {
                    $this->deleteStored($stored);

                    return $this->fail($e->getMessage(), 409);
                }
            }

            @set_time_limit(180);
            $result = $instagram->publish($channel, $caption, $items);
            if ($result['outcome'] !== 'ok') {
                $this->deleteStored($stored);
                $message = $result['outcome'] === 'token_invalid'
                    ? 'Your Instagram connection expired or posting is not allowed. Reconnect Instagram in your profile.'
                    : 'Instagram did not publish the post: ' . ($result['error'] ?? 'unknown error');

                return $this->fail($message, $result['outcome'] === 'unavailable' ? 502 : 422, 'instagram_' . $result['outcome']);
            }

            $post = $result['post'];
            $permalink = (string) ($post['permalink'] ?? '');
            $submission = $this->createSubmission($request, $task, $user->id, $assignment, $post, $permalink, $caption, array_column($items, 'url'));
        } catch (QueryException $e) {
            // Lost a race with a normal proof submit for the same task.
            if (TaskSubmission::where('task_id', $task->id)->where('user_id', $user->id)->exists()) {
                return $this->fail('You have already submitted this task.', 409, 'already_submitted');
            }
            throw $e;
        } finally {
            $lock->release();
        }

        // Same pipeline as a normal proof: screening, then the automatic check
        // (Instagram API) right after this response.
        $this->verificationService->screenSubmission($submission);
        $monitor->started($submission, $caption);
        $monitor->announce($submission->fresh(['task.campaign.business', 'user']), 'published', $caption);
        $posts->queue($submission);

        return response()->json([
            'success' => true,
            'message' => 'Posted on Instagram. Your proof was submitted automatically.',
            'data' => [
                'post' => ['id' => (string) $post['id'], 'permalink' => $permalink ?: null, 'timestamp' => $post['timestamp'] ?? null],
                'submission' => $submission->fresh()->load(['task.campaign', 'files', 'aiResult']),
            ],
        ], 201);
    }

    // ------------------------------------------------------------------

    private function createSubmission(Request $request, Task $task, int $userId, TaskAssignment $assignment, array $post, string $permalink, string $caption, array $mediaUrls): TaskSubmission
    {
        return DB::transaction(function () use ($request, $task, $userId, $assignment, $post, $permalink, $caption, $mediaUrls) {
            $sub = TaskSubmission::create([
                'task_id' => $task->id,
                'user_id' => $userId,
                'assignment_id' => $assignment->id,
                'status' => 'submitted',
                'verification_stage' => 'received',
                'proof_hash' => $this->fraudService->proofHash(['url' => $permalink ?: 'instagram-media:' . $post['id']]),
                'device_fingerprint' => $this->fraudService->deviceFingerprint($request->ip(), (string) $request->userAgent()),
                'proof_data_json' => [
                    'url' => $permalink ?: null,
                    'text_answer' => null,
                    'note' => 'Published on Instagram from eBizEarn.',
                    'published_via' => 'ebizearn',
                    'published_media' => $mediaUrls,
                    'submitted_ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ],
            ]);

            // Server-set only (never from the request).
            $sub->forceFill([
                'published_via' => 'ebizearn',
                'platform_media_id' => (string) $post['id'],
                'platform_post_url' => $permalink ?: null,
                'platform_posted_at' => isset($post['timestamp']) ? Carbon::parse($post['timestamp']) : now(),
            ])->saveQuietly();

            $assignment->update(['status' => 'submitted', 'completed_at' => now()]);

            return $sub;
        });
    }

    /**
     * Files to publish, each at a public HTTPS URL Instagram can download.
     * Photos are converted to JPEG (the only photo format Instagram's API takes).
     *
     * @return array{0: array<int, array{type: string, url: string}>, 1: string[], 2: ?string} items, stored paths, error
     */
    private function collectMedia(Request $request, Task $task): array
    {
        $items = [];
        $stored = [];
        $campaign = $task->campaign;

        if ($request->boolean('include_content_image') && $campaign?->content_image_url) {
            $items[] = ['type' => 'image', 'url' => $this->jpegUrl($campaign->content_image_url, $stored)];
        }

        $ids = array_map('intval', (array) $request->input('media_ids', []));
        if ($ids && $campaign) {
            $media = CampaignMedia::where('campaign_id', $campaign->id)->whereIn('id', $ids)->get()->sortBy(fn ($m) => array_search($m->id, $ids, true));
            if ($media->count() !== count(array_unique($ids))) {
                return [[], $stored, 'Some of the chosen campaign files no longer exist.'];
            }
            foreach ($media as $m) {
                $items[] = $m->type === 'video'
                    ? ['type' => 'video', 'url' => $m->url]
                    : ['type' => 'image', 'url' => $this->jpegFromDisk($m->getRawOriginal('path'), (string) $m->mime_type, $stored) ?? $m->url];
            }
        }

        /** @var UploadedFile $file */
        foreach ((array) $request->file('files', []) as $file) {
            $isVideo = str_starts_with((string) $file->getMimeType(), 'video/');
            if (!$isVideo && $file->getSize() > self::MAX_IMAGE_KB * 1024) {
                return [[], $stored, 'Each photo must be 8 MB or smaller.'];
            }
            $dir = 'instagram-posts/' . $request->user()->id;
            if ($isVideo) {
                $path = $file->storeAs($dir, Str::uuid() . '.' . ($file->extension() ?: 'mp4'), 'public');
                $stored[] = $path;
                $items[] = ['type' => 'video', 'url' => Storage::disk('public')->url($path)];
            } else {
                $path = $this->toJpeg((string) file_get_contents($file->getRealPath()), $dir, $stored);
                if (!$path) {
                    return [[], $stored, 'This photo could not be read. Use a JPG or PNG file.'];
                }
                $items[] = ['type' => 'image', 'url' => Storage::disk('public')->url($path)];
            }
        }

        if ($items === []) {
            return [[], $stored, 'Choose at least one photo or video to post.'];
        }
        if (count($items) > 10) {
            return [[], $stored, 'Instagram allows at most 10 photos or videos in one post.'];
        }

        // Instagram downloads the files itself: they must be reachable from the internet.
        foreach ($items as $item) {
            $host = strtolower((string) parse_url($item['url'], PHP_URL_HOST));
            if (!str_starts_with($item['url'], 'https://') || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.test') || str_ends_with($host, '.local')) {
                return [[], $stored, 'Instagram cannot download files from this server. APP_URL must be a public https:// address.'];
            }
        }

        return [$items, $stored, null];
    }

    /** A campaign photo on the public disk as JPEG (converted copy when it is PNG / WebP). */
    private function jpegFromDisk(string $path, string $mime, array &$stored): ?string
    {
        if (in_array(strtolower($mime), ['image/jpeg', 'image/jpg'], true)) {
            return null; // already fine — use the original URL
        }
        $disk = Storage::disk('public');
        if (!$disk->exists($path)) {
            return null;
        }
        $jpeg = $this->toJpeg((string) $disk->get($path), 'instagram-posts/converted', $stored);

        return $jpeg ? $disk->url($jpeg) : null;
    }

    /** The campaign's post image, converted to JPEG when it is stored on our public disk. */
    private function jpegUrl(string $url, array &$stored): string
    {
        $base = rtrim(Storage::disk('public')->url(''), '/') . '/';
        if (str_starts_with($url, $base) && !preg_match('/\.jpe?g$/i', $url)) {
            return $this->jpegFromDisk(substr($url, strlen($base)), 'image/png', $stored) ?? $url;
        }

        return $url;
    }

    /** Re-encode image bytes as JPEG on the public disk; returns the path or null. */
    private function toJpeg(string $bytes, string $dir, array &$stored): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            return null;
        }
        // Flatten transparency on white (JPEG has no alpha).
        $w = imagesx($img);
        $h = imagesy($img);
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
        ob_start();
        imagejpeg($canvas, null, 90);
        $jpeg = (string) ob_get_clean();

        $path = $dir . '/' . Str::uuid() . '.jpg';
        Storage::disk('public')->put($path, $jpeg);
        $stored[] = $path;

        return $path;
    }

    private function deleteStored(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk('public')->delete($path);
        }
    }

    private function isInstagramTask(Task $task): bool
    {
        return strtolower((string) ($task->platform ?: $task->campaign?->platform)) === 'instagram';
    }

    private function fail(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter(['success' => false, 'message' => $message, 'reason_code' => $code], fn ($v) => $v !== null), $status);
    }
}
