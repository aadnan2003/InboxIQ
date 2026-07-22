<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seeds the minimum reference data ClassifyTicketJob and
     * TicketController depend on to function at all: without teams and
     * categories, a classified ticket has nothing to route to; without
     * an agent, there's no one to demo the override endpoint with.
     *
     * Uses updateOrCreate throughout so this seeder is safe to re-run
     * against a database that already has data (idempotent), which
     * matters once you're also running `php artisan db:seed` in CI.
     */
    public function run(): void
    {
        $teams = $this->seedTeams();
        $this->seedCategories($teams);
        $this->seedStaffUsers($teams);
    }

    /**
     * @return array<string, Team> keyed by slug
     */
    private function seedTeams(): array
    {
        $definitions = [
            ['name' => 'Billing', 'slug' => 'billing'],
            ['name' => 'Technical', 'slug' => 'technical'],
            ['name' => 'Account Mgmt', 'slug' => 'account-mgmt'],
        ];

        $teams = [];
        foreach ($definitions as $definition) {
            $teams[$definition['slug']] = Team::updateOrCreate(
                ['slug' => $definition['slug']],
                ['name' => $definition['name']],
            );
        }

        return $teams;
    }

    /**
     * @param array<string, Team> $teams keyed by slug
     */
    private function seedCategories(array $teams): void
    {
        // slug values here are the exact labels the ML service is
        // expected to return from /classify -- if you change one here,
        // update the FastAPI bootstrap training data to match, or
        // routing will silently fail to resolve a team.
        $definitions = [
            ['name' => 'Bug Report', 'slug' => 'bug_report', 'team' => 'technical'],
            ['name' => 'Refund Request', 'slug' => 'account_access', 'team' => 'billing'],
            ['name' => 'Billing Issue', 'slug' => 'billing_issue', 'team' => 'billing'],
            ['name' => 'Feature Request', 'slug' => 'feature_request', 'team' => 'technical'],
            ['name' => 'General Inquiry', 'slug' => 'general_inquiry', 'team' => 'account-mgmt'],
        ];

        foreach ($definitions as $definition) {
            Category::updateOrCreate(
                ['slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'default_team_id' => $teams[$definition['team']]->id,
                ],
            );
        }
    }

    /**
     * @param array<string, Team> $teams keyed by slug
     */
    private function seedStaffUsers(array $teams): void
    {
        // Local/demo credentials only. Never seed a fixed password like
        // this against a production database -- this seeder is meant
        // for local development and the portfolio demo environment.
        User::updateOrCreate(
            ['email' => 'admin@inboxiq.test'],
            [
                'name' => 'InboxIQ Admin',
                'password' => Hash::make('password'),
                'role' => 'admin',
                'team_id' => null,
                'email_verified_at' => now(),
            ],
        );

        User::updateOrCreate(
            ['email' => 'agent@inboxiq.test'],
            [
                'name' => 'Sam the Support Agent',
                'password' => Hash::make('password'),
                'role' => 'agent',
                'team_id' => $teams['technical']->id,
                'email_verified_at' => now(),
            ],
        );
    }
}
