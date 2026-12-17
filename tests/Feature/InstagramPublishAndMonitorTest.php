<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Campaign;
use App\Models\CampaignMedia;
use App\Models\PostVerification;
use App\Models\SocialChannel;
use App\Models\Task;
use App\Models\TaskCategory;
use App\Models\TaskSubmission;
use App\Models\TaskType;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Verification\PostVerificationService;
use App\Services\Wallet\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Post to Instagram from the task page + the 6-hourly post watch:
 * the post is published through the official API, becomes the proof,
 * everyone (contributor, business, staff) is told, and edits / deletions /
 * restores during the task duration are noticed and announced.
 */
class InstagramPublishAndMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA_ID = '17900000000000777';
    private const PERMALINK = 'https://www.instagram.com/p/PUB777abc/';
    private const CAPTION = 'Fresh coffee every morning at Bean House! #beanhouse #coffee';

    /** live | deleted | edited | down */
    private string $media = 'live';
    /** Every graph.instagram.com POST, for assertions. */
    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        config([
            'verification.ai_provider' => 'manual',
            'verification.instagram.publish_enabled' => true,
            'verification.instagram.publish_wait_seconds' => 5,
        ]);
        Storage::fake('public', ['url' => 'https://app.ebizearn.example/storage']);

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (!str_contains($url, 'graph.instagram.com')) {
                return Http::response(['results' => [['flagged' => false, 'categories' => []]]]);
            }
            if ($request->method() === 'POST') {
                $this->posts[] = ['url' => $url, 'data' => $request->data()];
                if (str_ends_with($url, '/media_publish')) {
                    return Http::response(['id' => self::MEDIA_ID]);
                }

                return Http::response(['id' => 'container-' . count($this->posts)]);
            }
            if (str_contains($url, '/me?') || preg_match('#/me$#', parse_url($url, PHP_URL_PATH))) {
                return Http::response(['user_id' => '1789', 'username' => 'alice_ig']);
            }
            if (str_contains($url, 'container-')) {
                return Http::response(['status_code' => 'FINISHED']);
            }

            $post = [
                'id' => self::MEDIA_ID, 'permalink' => self::PERMALINK, 'username' => 'alice_ig',
                'timestamp' => now()->toIso8601String(), 'media_type' => 'IMAGE',
                'caption' => $this->media === 'edited' ? 'Totally different words now' : self::CAPTION,
            ];

            return match ($this->media) {
                'down' => Http::response(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 500),
                'deleted' => str_contains($url, '/me/media')
                    ? Http::response(['data' => []])
                    : Http::response(['error' => ['message' => 'Object with ID does not exist', 'code' => 100, 'error_subcode' => 33]], 400),
                default => str_contains($url, '/me/media') ? Http::response(['data' => [$post]]) : Http::response($post),
            };
        });
    }

    // ------------------------------------------------------------------ fixtures

    private function user(string $role): User
    {
        $user = User::forceCreate([
            'name' => ucfirst($role) . ' ' . Str::random(4),
            'email' => $role . Str::random(6) . '@example.com',
            'password' => Hash::make('V3r1fy!Strong'),
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
        Wallet::firstOrCreate(['user_id' => $user->id], ['currency' => 'USD', 'available_balance_cents' => 0]);

        return $user;
    }

    private function scenario(string $scopes = 'instagram_business_basic,instagram_business_content_publish'): array
    {
        $owner = $this->user('business');
        $business = Business::create(['owner_id' => $owner->id, 'company_name' => 'Bean House', 'status' => 'active']);
        $ledger = new WalletLedgerService();
        $bizWallet = Wallet::where('user_id', $owner->id)->first();
        $ledger->credit($bizWallet, 1000, 'deposit', 'Test deposit');
        $ledger->hold($bizWallet, 1000, 'campaign_funding', 'Escrow');

        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'business_id' => $business->id, 'category_id' => TaskCategory::firstOrFail()->id,
            'title' => 'Bean House launch', 'description' => 'Post our coffee photo with the caption.', 'status' => 'active',
            'platform' => 'instagram', 'total_budget_cents' => 1000, 'reward_per_task_cents' => 20,
            'target_contributors_count' => 10, 'remaining_budget_cents' => 1000, 'reserved_budget_cents' => 0,
        ]);
        $campaign->forceFill(['generated_content' => self::CAPTION])->save();

        $task = Task::create([
            'uuid' => (string) Str::uuid(), 'campaign_id' => $campaign->id, 'category_id' => $campaign->category_id,
            'task_type_id' => TaskType::where('key', 'follow')->firstOrFail()->id,
            'title' => 'Post our coffee photo', 'platform' => 'instagram', 'reward_cents' => 20,
            'slots_total' => 10, 'status' => 'available', 'retention_days' => 7,
        ]);

        // A campaign photo (PNG — must be converted to JPEG for Instagram).
        $png = imagecreatetruecolor(20, 20);
        ob_start();
        imagepng($png);
        Storage::disk('public')->put('campaign-media/coffee.png', (string) ob_get_clean());
        $photo = CampaignMedia::create([
            'campaign_id' => $campaign->id, 'type' => 'image', 'path' => 'campaign-media/coffee.png',
            'mime_type' => 'image/png', 'size_bytes' => 100, 'original_name' => 'coffee.png', 'sort_order' => 0,
        ]);

        $contributor = $this->user('contributor');
        SocialChannel::forceCreate([
            'user_id' => $contributor->id, 'platform' => 'instagram', 'handle' => 'alice_ig',
            'profile_url' => 'https://www.instagram.com/alice_ig/', 'status' => 'verified', 'connected_via' => 'oauth',
            'oauth_provider_user_id' => '1789', 'oauth_username' => 'alice_ig',
            'oauth_access_token' => Crypt::encryptString('ig-test-token'),
            'oauth_expires_at' => now()->addDays(50),
            'oauth_scopes' => $scopes, 'verification_code' => 'EBZ-TEST01',
        ]);

        return compact('owner', 'campaign', 'task', 'contributor', 'photo');
    }

    private function publish(User $contributor, Task $task, array $payload): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($contributor);

        return $this->post("/api/v1/tasks/{$task->id}/instagram/publish", $payload, ['Accept' => 'application/json']);
    }

    /** Publish with the campaign photo and run the automatic check. */
    private function published(): array
    {
        $s = $this->scenario();
        $this->publish($s['contributor'], $s['task'], ['caption' => self::CAPTION, 'media_ids' => [$s['photo']->id]])->assertStatus(201);
        app(PostVerificationService::class)->processPending(20);
        $s['sub'] = TaskSubmission::where('task_id', $s['task']->id)->firstOrFail();

        return $s;
    }

    // ------------------------------------------------------------------ publishing

    public function test_publishing_posts_to_instagram_submits_proof_and_notifies_everyone(): void
    {
        ['sub' => $sub, 'owner' => $owner, 'contributor' => $c] = $this->published();

        // Container → publish, on the contributor's account, photo as JPEG.
        $this->assertCount(2, $this->posts);
        $this->assertStringContainsString('/1789/media', $this->posts[0]['url']);
        $this->assertSame(self::CAPTION, $this->posts[0]['data']['caption']);
        $this->assertStringEndsWith('.jpg', $this->posts[0]['data']['image_url']);
        $this->assertStringEndsWith('/media_publish', $this->posts[1]['url']);

        $this->assertSame('ebizearn', $sub->published_via);
        $this->assertSame(self::MEDIA_ID, $sub->platform_media_id);
        $this->assertSame(self::PERMALINK, $sub->proof_data_json['url']);
        $this->assertSame('live', $sub->post_status);
        // API confirmed the post the server published → approved, reward pending.
        $this->assertSame('approved', $sub->status);
        $this->assertSame('pending_duration', $sub->reward_status);

        $this->assertSame(1, $c->notifications()->where('data->kind', 'post_published')->count());
        $this->assertSame(1, $owner->notifications()->where('data->kind', 'post_published')->count());
        // Admin / Super Admin bell reads the audit log.
        $this->assertTrue(AuditLog::where('action', 'submission.post_published')->where('entity_id', $sub->id)->exists());
        $this->assertStringNotContainsString('ig-test-token', json_encode($sub->toArray()));
    }

    public function test_publishing_is_refused_when_switched_off_or_not_allowed(): void
    {
        $s = $this->scenario('instagram_business_basic');
        // No publish permission granted.
        $this->publish($s['contributor'], $s['task'], ['caption' => self::CAPTION, 'media_ids' => [$s['photo']->id]])
            ->assertStatus(409)->assertJsonPath('reason_code', 'instagram_not_connected');

        config(['verification.instagram.publish_enabled' => false]);
        $this->publish($s['contributor'], $s['task'], ['caption' => self::CAPTION, 'media_ids' => [$s['photo']->id]])
            ->assertStatus(403);

        $this->assertSame([], $this->posts);
        $this->assertSame(0, TaskSubmission::where('task_id', $s['task']->id)->count());
    }

    public function test_publishing_needs_media_and_rejects_bad_captions(): void
    {
        $s = $this->scenario();
        $this->publish($s['contributor'], $s['task'], ['caption' => self::CAPTION])->assertStatus(422);
        $tags = implode(' ', array_map(fn ($i) => "#tag{$i}", range(1, 31)));
        $this->publish($s['contributor'], $s['task'], ['caption' => $tags, 'media_ids' => [$s['photo']->id]])->assertStatus(422);
        $this->assertSame([], $this->posts);
    }

    public function test_uploaded_photo_is_published(): void
    {
        $s = $this->scenario();
        $file = UploadedFile::fake()->image('mine.png', 40, 40);
        $this->publish($s['contributor'], $s['task'], ['caption' => self::CAPTION, 'files' => [$file]])->assertStatus(201);
        $this->assertStringEndsWith('.jpg', $this->posts[0]['data']['image_url']);
    }

    // ------------------------------------------------------------------ monitoring

    public function test_deleted_post_is_noticed_and_everyone_is_told_once(): void
    {
        ['sub' => $sub, 'owner' => $owner, 'contributor' => $c] = $this->published();

        // Not due before 6 hours.
        $this->media = 'deleted';
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('live', $sub->fresh()->post_status);

        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('deleted', $sub->fresh()->post_status);

        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();

        $this->assertSame(1, $c->notifications()->where('data->kind', 'post_deleted')->count());
        $this->assertSame(1, $owner->notifications()->where('data->kind', 'post_deleted')->count());
        $this->assertSame(1, AuditLog::where('action', 'submission.post_deleted')->count());
        $this->assertSame(1, PostVerification::where('submission_id', $sub->id)->where('stage', 'monitor')->where('outcome', 'failed')->count());
        // Money is decided at the final check, not here.
        $this->assertSame('pending_duration', $sub->fresh()->reward_status);

        // Restored → told again.
        $this->media = 'live';
        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('live', $sub->fresh()->post_status);
        $this->assertSame(1, $owner->notifications()->where('data->kind', 'post_restored')->count());
    }

    public function test_edited_caption_is_noticed(): void
    {
        ['sub' => $sub, 'owner' => $owner] = $this->published();

        $this->media = 'edited';
        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();

        $sub->refresh();
        $this->assertSame('edited', $sub->post_status);
        $this->assertSame('Totally different words now', $sub->post_caption);
        $n = $owner->notifications()->where('data->kind', 'post_edited')->firstOrFail();
        $this->assertStringContainsString('required text is missing', $n->data['body']);
        $this->assertTrue(AuditLog::where('action', 'submission.post_edited')->exists());
    }

    public function test_watch_stops_after_the_task_duration(): void
    {
        ['sub' => $sub] = $this->published();

        $this->media = 'deleted';
        $this->travel(8)->days();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('live', $sub->fresh()->post_status, 'the final check takes over after the duration');
    }

    public function test_unreachable_post_is_reported_after_repeated_failures(): void
    {
        ['sub' => $sub, 'contributor' => $c] = $this->published();

        $this->media = 'down';
        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('live', $sub->fresh()->post_status, 'one failure is not news');

        $this->travel(7)->hours();
        $this->artisan('instagram:monitor-posts')->assertSuccessful();
        $this->assertSame('unreachable', $sub->fresh()->post_status);
        $this->assertSame(1, $c->notifications()->where('data->kind', 'post_unreachable')->count());
    }
}
