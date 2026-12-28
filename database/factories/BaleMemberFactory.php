<?php

namespace Database\Factories;

use App\Models\BaleMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BaleMember>
 */
class BaleMemberFactory extends Factory
{
    public function definition(): array
    {
        $chatId = (string) fake()->unique()->numerify('7#######');

        return [
            'chat_id' => $chatId,
            'bale_user_id' => $chatId,
            'username' => fake()->unique()->userName(),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'status' => BaleMember::STATUS_PENDING,
            'is_owner' => false,
            'requested_at' => now(),
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => BaleMember::STATUS_APPROVED,
            'decided_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn () => [
            'status' => BaleMember::STATUS_REJECTED,
            'decided_at' => now(),
        ]);
    }

    public function owner(): static
    {
        return $this->state(fn () => [
            'status' => BaleMember::STATUS_APPROVED,
            'is_owner' => true,
            'decided_at' => now(),
        ]);
    }
}
