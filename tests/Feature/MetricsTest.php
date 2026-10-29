<?php

use App\Enums\Phase;
use App\Enums\RunDifficulty;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Models\Run;
use Inertia\Testing\AssertableInertia as Assert;

it('shows the success, first-try and fix rates per difficulty', function () {
    Run::factory()->create(['status' => RunStatus::Succeeded, 'difficulty' => RunDifficulty::Easy, 'duration_ms' => 60000, 'cost_usd' => 1]);
    Run::factory()->create(['status' => RunStatus::Succeeded, 'difficulty' => RunDifficulty::Hard, 'fix_attempts' => 1, 'duration_ms' => 120000, 'cost_usd' => 2]);
    Run::factory()->create(['status' => RunStatus::Failed, 'difficulty' => RunDifficulty::Hard, 'fix_attempts' => 1, 'stop_reason' => 'repeated_failure']);
    Run::factory()->create(['status' => RunStatus::Running]);

    $this->get('/metrics')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('metrics/index')
        ->where('groups.0.key', 'all')
        ->where('groups.0.runs', 3)
        ->where('groups.0.success_rate', 67)
        ->where('groups.0.first_try_rate', 33)
        ->where('groups.0.fix_rate', 50)
        ->where('groups.0.average_duration', '1m30s')
        ->where('groups.1.key', 'easy')
        ->where('groups.1.success_rate', 100)
        ->where('groups.2.key', 'medium')
        ->where('groups.2.runs', 0)
        ->where('groups.2.success_rate', null)
        ->where('groups.3.key', 'hard')
        ->where('groups.3.success_rate', 50)
        ->where('stopReasons', [['reason' => 'repeated_failure', 'count' => 1]]));
});

it('counts every failed check attempt', function () {
    $run = Run::factory()->create(['status' => RunStatus::Failed]);
    $run->steps()->create(['phase' => Phase::Tests, 'attempt' => 0, 'status' => StepStatus::Failed, 'started_at' => now()]);
    $run->steps()->create(['phase' => Phase::Tests, 'attempt' => 1, 'status' => StepStatus::Failed, 'started_at' => now()]);
    $run->steps()->create(['phase' => Phase::Pint, 'attempt' => 0, 'status' => StepStatus::Succeeded, 'started_at' => now()]);

    $this->get('/metrics')->assertInertia(fn (Assert $page) => $page
        ->where('checkFailures', [
            ['check' => 'pint', 'count' => 0],
            ['check' => 'phpstan', 'count' => 0],
            ['check' => 'tests', 'count' => 2],
        ]));
});

it('leaves out runs stopped by hand or by the Claude usage limit', function () {
    Run::factory()->create(['status' => RunStatus::Succeeded]);
    Run::factory()->create(['status' => RunStatus::Aborted]);
    $limited = Run::factory()->create(['status' => RunStatus::Error, 'stop_reason' => 'agent_error']);
    $limited->events()->create(['phase' => Phase::Build, 'sequence' => 1, 'type' => 'rate_limit', 'summary' => 'rejected (five_hour)', 'occurred_at' => now()]);

    $this->get('/metrics')->assertInertia(fn (Assert $page) => $page
        ->where('groups.0.runs', 1)
        ->where('groups.0.success_rate', 100)
        ->where('excluded', ['usage_limit' => 1, 'aborted' => 1]));
});
