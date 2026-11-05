<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function inboxNotice(User $user, array $attributes = []): int
{
    return DB::table('notifications')->insertGetId(array_merge([
        'user_id' => $user->user_id,
        'category' => 'Dokumen',
        'channel' => 'IN_APP',
        'title' => 'Dokumen kedaluwarsa',
        'message' => 'Perbarui dokumen',
        'is_read' => false,
        'delivery_status' => 'SENT',
        'created_at' => now(),
    ], $attributes), 'notification_id');
}

it('only lists the users delivered in-app notifications with counts and filters', function () {
    $user = User::factory()->create();
    inboxNotice($user);
    inboxNotice($user, ['category' => null, 'is_read' => true]);
    inboxNotice($user, ['channel' => 'EMAIL']);
    inboxNotice($user, ['delivery_status' => 'PENDING']);
    inboxNotice(User::factory()->create());
    $this->actingAs($user)->getJson('/api/notifications?is_read=false&category=Dokumen&limit=1')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_read', false)
        ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.unread_count', 1)
        ->assertJsonPath('meta.category_counts.Pengajuan', 1)->assertJsonPath('meta.category_counts.Dokumen', 1);
    $this->getJson('/api/notifications?category=Pengajuan')->assertOk()->assertJsonPath('data.0.category', 'Pengajuan');
    $this->getJson('/api/notifications?is_read=true')->assertOk()->assertJsonCount(1, 'data');
});

it('marks one or all as read idempotently without changing another inbox or email', function () {
    $user = User::factory()->create();
    $first = inboxNotice($user);
    $second = inboxNotice($user);
    $foreign = inboxNotice(User::factory()->create());
    $email = inboxNotice($user, ['channel' => 'EMAIL']);
    $this->actingAs($user)->putJson("/api/notifications/{$foreign}/read")->assertNotFound();
    $this->putJson("/api/notifications/{$email}/read")->assertNotFound();
    $this->putJson("/api/notifications/{$first}/read")->assertOk();
    $this->putJson("/api/notifications/{$first}/read")->assertOk();
    $this->putJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated_count', 1);
    $this->putJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.updated_count', 0);
    $this->assertDatabaseHas('notifications', ['notification_id' => $second, 'is_read' => true]);
    $this->assertDatabaseHas('notifications', ['notification_id' => $foreign, 'is_read' => false]);
    $this->assertDatabaseHas('notifications', ['notification_id' => $email, 'is_read' => false]);
});

it('requires authentication and validates inbox filters', function () {
    $this->getJson('/api/notifications')->assertUnauthorized();
    $this->putJson('/api/notifications/read-all')->assertUnauthorized();
    $this->putJson('/api/notifications/1/read')->assertUnauthorized();
    $this->actingAs(User::factory()->create())->getJson('/api/notifications?limit=101&is_read=bad&category=bad')->assertUnprocessable();
});

it('normalizes old categories consistently in results filters and counts', function () {
    $user = User::factory()->create();
    foreach (['SUBMISSION_STATUS', 'Pengajuan', 'EVALUATION_RESULT', 'Penilaian', 'Keputusan'] as $category) {
        inboxNotice($user, ['category' => $category]);
    }
    inboxNotice(User::factory()->create(), ['category' => 'EVALUATION_RESULT']);

    $this->actingAs($user)->getJson('/api/notifications?category=Penilaian')
        ->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.category', 'Penilaian')->assertJsonPath('data.1.category', 'Penilaian')
        ->assertJsonPath('meta.category_counts.Pengajuan', 2)
        ->assertJsonPath('meta.category_counts.Penilaian', 2)
        ->assertJsonPath('meta.category_counts.Keputusan', 1)
        ->assertJsonMissingPath('meta.category_counts.EVALUATION_RESULT');
    $this->getJson('/api/notifications?category=Pengajuan')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/notifications?category=Keputusan')->assertOk()->assertJsonCount(1, 'data');
});
