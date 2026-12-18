<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuditActivitySeparationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name, string $role): User
    {
        return User::create([
            'name' => $name,
            'first_name' => explode(' ', $name)[0],
            'last_name' => explode(' ', $name)[1] ?? 'Test',
            'email' => strtolower(str_replace(' ', '.', $name)).'_'.uniqid().'@example.test',
            'role' => $role,
            'status' => User::STATUS_ACTIVE,
            'password' => 'password123',
        ]);
    }

    private function log(User $user, string $type, ?User $actor = null, string $description = ''): ActivityLog
    {
        return ActivityLog::create([
            'user_id' => $user->id,
            'actor_id' => $actor?->id ?? $user->id,
            'type' => $type,
            'description' => $description ?: $type,
        ]);
    }

    public function test_account_audit_shows_authentication_and_account_events_for_every_role_only(): void
    {
        $admin = $this->makeUser('Ada Admin', 'admin');
        $farmer = $this->makeUser('Felix Farmer', 'farmer');
        $store = $this->makeUser('Sofia Store', 'store_owner');

        foreach ([$admin, $farmer, $store] as $user) {
            $this->log($user, ActivityLog::TYPE_LOGIN);
        }
        $this->log($admin, ActivityLog::TYPE_USER_INVITED);
        $this->log($farmer, ActivityLog::TYPE_CROP_PLANTED);
        $this->log($store, ActivityLog::TYPE_PRODUCT_CREATED);

        $page = $this->actingAs($admin)->get(route('admin.audit.index'))->assertOk();
        $page->assertViewHas('activities', function ($activities) {
            return $activities->getCollection()->pluck('type')->sort()->values()->all() === [
                ActivityLog::TYPE_LOGIN,
                ActivityLog::TYPE_LOGIN,
                ActivityLog::TYPE_LOGIN,
                ActivityLog::TYPE_USER_INVITED,
            ];
        });
        $page->assertViewHas('categories', function ($categories) {
            return $categories->keys()->all() === ['auth', 'account'];
        });
        $page->assertViewHas('users', function ($users) use ($admin, $farmer, $store) {
            return $users->pluck('id')->contains($admin->id)
                && $users->pluck('id')->contains($farmer->id)
                && $users->pluck('id')->contains($store->id);
        });
    }

    public function test_association_activity_includes_admin_and_farmer_actions_but_not_store_or_account_events(): void
    {
        $admin = $this->makeUser('Ada Admin', 'admin');
        $farmer = $this->makeUser('Felix Farmer', 'farmer');
        $store = $this->makeUser('Sofia Store', 'store_owner');

        $this->log($farmer, ActivityLog::TYPE_CROP_PLANTED, description: 'Farmer planted crop');
        $this->log($farmer, ActivityLog::TYPE_CROP_CONFIRMED, $admin, 'Admin confirmed crop');
        $this->log($admin, ActivityLog::TYPE_EVENT_CREATED, description: 'Admin created event');

        // Recipient copies of association events should not duplicate the action.
        $this->log($admin, ActivityLog::TYPE_CROP_PLANTED, $farmer, 'Admin notification copy');
        $this->log($farmer, ActivityLog::TYPE_EVENT_CREATED, $admin, 'Farmer event notification copy');

        $this->log($store, ActivityLog::TYPE_PRODUCT_CREATED, description: 'Store created product');
        $this->log($farmer, ActivityLog::TYPE_LOGIN, description: 'Farmer signed in');
        $this->log($admin, ActivityLog::TYPE_USER_INVITED, description: 'Admin invited account');

        $page = $this->actingAs($admin)->get(route('admin.activity.index'))->assertOk();
        $page->assertViewHas('activities', function ($activities) {
            return $activities->getCollection()->pluck('description')->sort()->values()->all() === [
                'Admin confirmed crop',
                'Admin created event',
                'Farmer planted crop',
            ];
        });
        $page->assertViewHas('users', function ($users) use ($admin, $farmer, $store) {
            return $users->pluck('id')->contains($admin->id)
                && $users->pluck('id')->contains($farmer->id)
                && $users->pluck('id') === false->contains($store->id);
        });
    }
}
