<?php

namespace Database\Factories;

use App\Models\Category;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    protected $model = Ticket::class;

    /**
     * Paired subject/body samples spanning the categories in
     * DatabaseSeeder, so factory-generated tickets look like plausible
     * input to the ML service rather than generic lorem ipsum -- useful
     * if you want to smoke-test classification against seeded data.
     */
    private const SAMPLES = [
        [
            'subject' => 'App crashes every time I try to export a report',
            'body' => 'This has happened three times today. Please help urgently, it is blocking my end of month reporting.',
        ],
        [
            'subject' => 'Charged twice for my subscription this month',
            'body' => 'My latest invoice shows a duplicate charge for the Pro plan. Can you correct this and refund the extra charge?',
        ],
        [
            'subject' => 'Cannot log into my account',
            'body' => 'I keep getting an invalid password error even right after resetting it. My account is locked and I need access restored.',
        ],
        [
            'subject' => 'Feature request: dark mode for the dashboard',
            'body' => 'It would be great if you added a dark theme option, several of us on the team would use it daily.',
        ],
        [
            'subject' => 'Question about your pricing plans',
            'body' => 'Just wondering what is included in the Pro plan versus the Business plan before we decide to upgrade.',
        ],
        [
            'subject' => 'Refund needed for accidental annual upgrade',
            'body' => 'I meant to stay on the monthly plan but got upgraded to annual by mistake, please refund the difference.',
        ],
    ];

    public function definition(): array
    {
        $sample = $this->faker->randomElement(self::SAMPLES);

        return [
            'customer_id' => User::factory()->state(['role' => 'customer']),
            'assigned_agent_id' => null,
            'team_id' => null,
            'category_id' => null,
            'subject' => $sample['subject'],
            'body' => $sample['body'],
            'status' => 'open',
            'urgency' => null,
            'sentiment' => null,
            'classification_source' => 'unclassified',
            'classification_confidence' => null,
            'classified_at' => null,
        ];
    }

    /**
     * A ticket that has already been through AI classification. Picks a
     * real seeded Category when one exists (run DatabaseSeeder first);
     * otherwise leaves category/team null rather than depending on a
     * CategoryFactory that this project doesn't define.
     */
    public function classified(): static
    {
        return $this->state(function () {
            $category = Category::inRandomOrder()->first();

            return [
                'category_id' => $category?->id,
                'team_id' => $category?->default_team_id,
                'urgency' => $this->faker->randomElement(['low', 'medium', 'high', 'critical']),
                'sentiment' => $this->faker->randomElement(['positive', 'neutral', 'negative']),
                'classification_source' => 'ai',
                'classification_confidence' => $this->faker->randomFloat(3, 0.40, 0.98),
                'classified_at' => now(),
            ];
        });
    }

    /** A ticket still waiting on classification (e.g. ML service was down). */
    public function unclassified(): static
    {
        return $this->state(fn () => [
            'category_id' => null,
            'team_id' => null,
            'urgency' => null,
            'sentiment' => null,
            'classification_source' => 'unclassified',
            'classification_confidence' => null,
            'classified_at' => null,
        ]);
    }

    /** A ticket assigned to a specific agent, routed to that agent's team. */
    public function assignedTo(User $agent): static
    {
        return $this->state(fn () => [
            'assigned_agent_id' => $agent->id,
            'team_id' => $agent->team_id,
        ]);
    }
}
