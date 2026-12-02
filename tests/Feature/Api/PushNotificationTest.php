<?php

namespace Tests\Feature\Api;

use App\Models\DeviceToken;
use App\Models\SchoolClass;
use App\Models\Teacher;
use App\Models\UserNotification;
use App\Services\NotificationService;
use App\Services\PushService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;

/** Token perangkat dan pengiriman push FCM untuk setiap notifikasi. */
class PushNotificationTest extends AdminTestCase
{
    private Teacher $teacher;
    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->teacher = $this->makeTeacher();
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm').'.json';
        file_put_contents($this->credentials, json_encode([
            'project_id' => 'smart-school-test',
            'client_email' => 'push@smart-school-test.iam.gserviceaccount.com',
            'private_key' => 'tidak-dipakai-karena-token-di-cache',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function enablePush(): void
    {
        config(['services.fcm.credentials' => $this->credentials]);
        Cache::put('fcm.access_token', 'token-akses-palsu', 60);
    }

    private function notify(): void
    {
        app(NotificationService::class)->homeroomAssigned(new SchoolClass(['name' => '8-A']), $this->teacher);
        $this->app->terminate(); // Menjalankan pekerjaan afterResponse.
    }

    public function test_register_and_remove_device_token(): void
    {
        Sanctum::actingAs($this->teacher->user);
        $this->postJson('/api/auth/device-token', ['token' => 'hp-1'])->assertOk();
        $this->postJson('/api/auth/device-token', ['token' => 'hp-1'])->assertOk(); // idempoten
        $this->assertSame(1, DeviceToken::count());

        // HP yang sama dipakai login akun lain: token pindah pemilik.
        $other = $this->makeTeacher('9999888877776666', 'lain@example.com');
        Sanctum::actingAs($other->user);
        $this->postJson('/api/auth/device-token', ['token' => 'hp-1', 'platform' => 'android'])->assertOk();
        $this->assertSame($other->user_id, DeviceToken::sole()->user_id);

        // Akun lain tidak bisa menghapus token milik orang lain.
        Sanctum::actingAs($this->teacher->user);
        $this->deleteJson('/api/auth/device-token', ['token' => 'hp-1'])->assertOk();
        $this->assertSame(1, DeviceToken::count());

        Sanctum::actingAs($other->user);
        $this->deleteJson('/api/auth/device-token', ['token' => 'hp-1'])->assertOk();
        $this->assertSame(0, DeviceToken::count());
    }

    public function test_without_credentials_no_push_is_sent(): void
    {
        Http::fake();
        DeviceToken::create(['user_id' => $this->teacher->user_id, 'token' => 'hp-1']);

        $this->notify();

        $this->assertSame(1, UserNotification::count());
        Http::assertNothingSent();
    }

    public function test_notification_is_pushed_to_every_device_of_recipient(): void
    {
        $this->enablePush();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);
        DeviceToken::create(['user_id' => $this->teacher->user_id, 'token' => 'hp-1']);
        DeviceToken::create(['user_id' => $this->teacher->user_id, 'token' => 'hp-2']);

        $this->notify();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/smart-school-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer token-akses-palsu')
            && $request['message']['token'] === 'hp-1'
            && $request['message']['notification']['title'] === 'Wali Kelas'
            && $request['message']['data']['type'] === 'homeroom_assigned'
            && $request['message']['data']['class_id'] === '');
    }

    public function test_dead_token_is_removed(): void
    {
        $this->enablePush();
        Http::fake(['fcm.googleapis.com/*' => Http::response([
            'error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]],
        ], 404)]);
        DeviceToken::create(['user_id' => $this->teacher->user_id, 'token' => 'hp-lama']);

        $this->notify();

        $this->assertSame(0, DeviceToken::count());
        $this->assertSame(1, UserNotification::count()); // Notifikasi di aplikasi tetap tersimpan.
    }

    public function test_message_data_values_are_strings(): void
    {
        $notification = new UserNotification([
            'type' => 'student_absent', 'title' => 'T', 'body' => 'B',
            'data' => ['student_id' => 5, 'date' => '2026-11-23', 'extra' => ['a' => 1]],
        ]);
        $notification->id = 9;

        $message = app(PushService::class)->message($notification, 'hp-1');

        $this->assertSame(['student_id' => '5', 'date' => '2026-11-23', 'extra' => '{"a":1}', 'notification_id' => '9', 'type' => 'student_absent'], $message['data']);
        $this->assertSame('high', $message['android']['priority']);
    }
}
