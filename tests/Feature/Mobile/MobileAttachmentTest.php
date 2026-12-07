<?php

namespace Tests\Feature\Mobile;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\Support\MobileFixtures;
use Tests\TestCase;

/** Photo (MMS) replies over the same ConversationSender, with the in-memory messaging adapter. */
class MobileAttachmentTest extends TestCase
{
    use MobileFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMobileFixtures();
    }

    protected function tearDown(): void
    {
        foreach (glob(public_path('mms/mms_*')) ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function postMedia(string $token, string $url, array $fields, ?UploadedFile $file)
    {
        $this->app['auth']->forgetGuards();

        return $this->call('POST', $url, $fields, [], $file ? ['media' => $file] : [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'multipart/form-data',
        ]);
    }

    public function test_a_photo_reply_is_sent_as_mms_and_recorded_once_on_replay(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $box = $this->conversation($business);
        $token = $this->tokenFor($owner);
        $url = $this->path($workspace, $business, "conversations/{$box->uid}/reply");
        $key = (string) Str::uuid();
        $photo = UploadedFile::fake()->image('roof.jpg', 40, 40);

        $r = $this->postMedia($token, $url, ['body' => 'Here is the roof', 'idempotency_key' => $key], $photo); $r->assertOk()->assertJsonPath('data.message.send_uid', $key);
        $this->postMedia($token, $url, ['body' => 'Here is the roof', 'idempotency_key' => $key], UploadedFile::fake()->image('roof.jpg', 40, 40))->assertOk();

        $this->assertCount(1, $this->fakeAdapter->sentRequests);
        $row = DB::table('chat_box_messages')->where('direction', 'outgoing')->sole();
        $this->assertSame('mms', $row->sms_type);
        $this->assertNotEmpty($row->media_url);

        $thread = $this->mobile($token, 'GET', $this->path($workspace, $business, "conversations/{$box->uid}"))->assertOk();
        $this->assertNotEmpty(collect($thread->json('data.messages'))->last()['media_url'] ?? null);
    }

    public function test_a_photo_alone_is_allowed_and_a_non_media_file_is_refused_without_a_send(): void
    {
        [$owner, $business, $workspace] = $this->managedTenant();
        $box = $this->conversation($business);
        $token = $this->tokenFor($owner);
        $url = $this->path($workspace, $business, "conversations/{$box->uid}/reply");

        $this->postMedia($token, $url, ['idempotency_key' => (string) Str::uuid()], UploadedFile::fake()->image('a.png', 20, 20))->assertOk();
        $this->assertCount(1, $this->fakeAdapter->sentRequests);

        $this->postMedia($token, $url, ['body' => 'x', 'idempotency_key' => (string) Str::uuid()], UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'))->assertStatus(422);
        $this->assertCount(1, $this->fakeAdapter->sentRequests);
    }
}
