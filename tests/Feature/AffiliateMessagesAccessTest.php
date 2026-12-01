<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AffiliateMessagesAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('messages');
        Schema::dropIfExists('booking_payments');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->unique();
            $table->string('role');
            $table->string('avatar_path')->nullable();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('booking_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('psychologist_user_id')->nullable();
            $table->string('status');
            $table->string('approval_status')->nullable();
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sender_id');
            $table->unsignedInteger('receiver_id');
            $table->text('message');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('booking_payments');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function test_affiliate_contacts_include_admins_affiliates_and_assigned_clients_only(): void
    {
        $affiliate = $this->user('AFFILIATE');
        $admin = $this->user('ADMIN');
        $otherAffiliate = $this->user('AFFILIATE');
        $assignedClient = $this->user('ADMIN');
        $unassignedClient = $this->user('CLIENT');
        $rejectedClient = $this->user('CLIENT');

        DB::table('booking_payments')->insert([
            [
                'user_id' => $assignedClient->id,
                'psychologist_user_id' => $affiliate->id,
                'status' => 'verified',
                'approval_status' => 'approved',
            ],
            [
                'user_id' => $rejectedClient->id,
                'psychologist_user_id' => $affiliate->id,
                'status' => 'rejected',
                'approval_status' => null,
            ],
        ]);

        $this->actingAs($affiliate, 'sanctum')
            ->getJson('/api/messages/contacts')
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonFragment(['id' => (string) $admin->id])
            ->assertJsonFragment(['id' => (string) $otherAffiliate->id])
            ->assertJsonFragment(['id' => (string) $assignedClient->id, 'role' => 'CLIENT'])
            ->assertJsonMissing(['id' => (string) $unassignedClient->id])
            ->assertJsonMissing(['id' => (string) $rejectedClient->id]);
    }

    public function test_affiliate_cannot_read_or_send_messages_to_an_unassigned_client(): void
    {
        $affiliate = $this->user('AFFILIATE');
        $client = $this->user('CLIENT');

        $this->actingAs($affiliate, 'sanctum')
            ->getJson('/api/messages?contact_id=' . $client->id)
            ->assertForbidden();

        $this->actingAs($affiliate, 'sanctum')
            ->postJson('/api/messages', [
                'receiver_id' => $client->id,
                'message' => 'Hello',
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_affiliate_can_read_and_message_an_assigned_client(): void
    {
        $affiliate = $this->user('AFFILIATE');
        $client = $this->user('ADMIN');
        DB::table('booking_payments')->insert([
            'user_id' => $client->id,
            'psychologist_user_id' => $affiliate->id,
            'status' => 'verified',
            'approval_status' => 'approved',
        ]);

        $this->actingAs($affiliate, 'sanctum')
            ->getJson('/api/messages?contact_id=' . $client->id)
            ->assertOk()
            ->assertExactJson([]);

        $this->actingAs($affiliate, 'sanctum')
            ->postJson('/api/messages', [
                'receiver_id' => $client->id,
                'message' => 'Hello',
            ])
            ->assertOk()
            ->assertJsonPath('receiver_id', $client->id)
            ->assertJsonPath('message', 'Hello');

        $this->assertDatabaseHas('messages', [
            'sender_id' => $affiliate->id,
            'receiver_id' => $client->id,
            'message' => 'Hello',
        ]);
    }

    public function test_existing_client_conversations_remain_in_contacts_and_sort_by_latest_message(): void
    {
        $affiliate = $this->user('AFFILIATE');
        $olderClient = $this->user('CLIENT');
        $recentClient = $this->user('CLIENT');
        $now = now();

        DB::table('messages')->insert([
            [
                'sender_id' => $affiliate->id,
                'receiver_id' => $olderClient->id,
                'message' => 'Earlier conversation',
                'created_at' => $now->copy()->subHour(),
                'updated_at' => $now->copy()->subHour(),
            ],
            [
                'sender_id' => $recentClient->id,
                'receiver_id' => $affiliate->id,
                'message' => 'Recent incoming message',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $response = $this->actingAs($affiliate, 'sanctum')
            ->getJson('/api/messages/contacts')
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment(['id' => (string) $olderClient->id])
            ->assertJsonFragment(['id' => (string) $recentClient->id]);

        $this->assertSame((string) $recentClient->id, $response->json('0.id'));

        $this->actingAs($affiliate, 'sanctum')
            ->getJson('/api/messages?contact_id=' . $recentClient->id)
            ->assertOk()
            ->assertJsonCount(1);

        $this->actingAs($affiliate, 'sanctum')
            ->postJson('/api/messages', [
                'receiver_id' => $recentClient->id,
                'message' => 'Following up',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Following up');
    }

    private function user(string $role): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'first_name' => $role,
            'last_name' => 'User ' . $counter,
            'email' => strtolower($role) . $counter . '@example.test',
            'role' => $role,
            'password' => 'password',
        ]);
    }
}
