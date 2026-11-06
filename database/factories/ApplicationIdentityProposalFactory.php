<?php

namespace Database\Factories;

use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationIdentityProposal>
 */
class ApplicationIdentityProposalFactory extends Factory
{
    protected $model = ApplicationIdentityProposal::class;

    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'application_id' => Application::factory(),
            'candidate_application_ids' => [],
            'status' => 'pending',
            'resolved_at' => null,
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'pending',
            'resolved_at' => null,
        ]);
    }

    public function confirmed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'confirmed',
            'resolved_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'rejected',
            'resolved_at' => now(),
        ]);
    }

    /**
     * @param  array<int>  $candidateIds
     */
    public function withCandidates(array $candidateIds): static
    {
        return $this->state(fn (array $attributes) => [
            'candidate_application_ids' => $candidateIds,
        ]);
    }
}
