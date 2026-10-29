<?php

namespace Database\Seeders;

use App\Enums\Phase;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Models\Project;
use App\Models\Run;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * Fills the database with finished runs that look like real ones, so the
 * Runs pages can be tried out without spending Claude tokens.
 *
 * php artisan db:seed --class=FakeRunSeeder
 */
class FakeRunSeeder extends Seeder
{
    protected CarbonImmutable $clock;

    protected int $sequence = 0;

    public function run(): void
    {
        $project = Project::firstOrCreate(['name' => 'demo-shop'], [
            'path' => '/tmp/demo-shop',
            'branch' => 'main',
            'remote' => 'origin',
        ]);

        $this->succeededRun($project);
        $this->fixedRun($project);
        $this->failedRun($project);
    }

    protected function succeededRun(Project $project): void
    {
        $run = $this->startRun($project, 'Voeg een contactformulier toe aan de homepage', now()->subHours(3));

        $this->setup($run);
        $this->plan($run, 'contactformulier');
        $this->build($run, [
            ['Write', 'app/Http/Controllers/ContactController.php'],
            ['Write', 'resources/views/contact.blade.php'],
            ['Edit', 'routes/web.php'],
            ['Write', 'tests/Feature/ContactFormTest.php'],
        ]);
        $this->checks($run, 0);
        $this->finish($run, RunStatus::Succeeded, 'checks_passed');
    }

    protected function fixedRun(Project $project): void
    {
        $run = $this->startRun($project, 'Laat klanten hun bestellingen als PDF downloaden', now()->subHour());

        $this->setup($run);
        $this->plan($run, 'PDF-download van bestellingen');
        $this->build($run, [
            ['Read', 'app/Models/Order.php'],
            ['Write', 'app/Http/Controllers/OrderPdfController.php'],
            ['Edit', 'routes/web.php'],
            ['Write', 'tests/Feature/OrderPdfTest.php'],
        ]);
        $this->checks($run, 0, failing: Phase::Tests);
        $this->fix($run, 1, ['Read', 'tests/Feature/OrderPdfTest.php'], ['Edit', 'app/Http/Controllers/OrderPdfController.php']);
        $this->checks($run, 1);
        $this->finish($run, RunStatus::Succeeded, 'checks_passed', fixAttempts: 1);
    }

    protected function failedRun(Project $project): void
    {
        $run = $this->startRun($project, 'Voeg kortingscodes toe aan de winkelwagen', now()->subMinutes(20));

        $this->setup($run);
        $this->plan($run, 'kortingscodes');
        $this->build($run, [
            ['Write', 'app/Models/DiscountCode.php'],
            ['Write', 'database/migrations/2026_10_28_000000_create_discount_codes_table.php'],
            ['Edit', 'app/Services/Cart.php'],
        ]);
        $this->checks($run, 0, failing: Phase::Tests);
        $this->fix($run, 1, ['Edit', 'app/Services/Cart.php']);
        $this->checks($run, 1, failing: Phase::Tests);
        $this->event($run, Phase::Fix, 'pipeline.warning', 'Same phpstan failure as before the fix, stopping');
        $this->finish($run, RunStatus::Failed, 'repeated_failure', fixAttempts: 1, failedCheck: Phase::Tests);
    }

    protected function startRun(Project $project, string $prompt, CarbonImmutable $startedAt): Run
    {
        $this->clock = $startedAt;
        $this->sequence = 0;

        $run = $project->runs()->create([
            'prompt' => $prompt,
            'status' => RunStatus::Running,
            'model' => 'claude-sonnet-5-5',
            'started_at' => $startedAt,
        ]);

        $run->forceFill([
            'branch' => "pipeline/run-{$run->id}",
            'worktree_path' => "/tmp/pipeline-worktrees/run-{$run->id}",
        ])->save();

        File::deleteDirectory($run->storagePath());

        return $run;
    }

    protected function setup(Run $run): void
    {
        $this->step($run, Phase::Setup, 0, 8);
    }

    protected function plan(Run $run, string $feature): void
    {
        $this->step($run, Phase::Plan, 0, 45, function () use ($run, $feature) {
            $this->event($run, Phase::Plan, 'assistant.text', "Ik bekijk eerst hoe het project is opgebouwd voordat ik een plan maak voor {$feature}.");
            $this->event($run, Phase::Plan, 'tool_use', 'Read composer.json', 'Read');
            $this->event($run, Phase::Plan, 'tool_use', 'Read routes/web.php', 'Read');
            $this->event($run, Phase::Plan, 'tool_use', 'Write .pipeline/plan.md', 'Write');
            $this->event($run, Phase::Plan, 'tool_use', 'Write .pipeline/aannames.md', 'Write');
            $this->event($run, Phase::Plan, 'assistant.text', 'Het plan staat klaar in .pipeline/plan.md.');
            $this->event($run, Phase::Plan, 'result', 'success · 9 turns · $0.1840 · 42.3s');
        });

        File::ensureDirectoryExists($run->storagePath());
        File::put($run->storagePath('plan.md'), "# Plan: {$feature}\n\n1. Bestaande code verkennen\n2. Controller, view en route toevoegen\n3. Feature test schrijven\n");
        File::put($run->storagePath('aannames.md'), "# Aannames\n\n- De bestaande layout wordt hergebruikt.\n- Alleen ingelogde gebruikers krijgen toegang.\n");
    }

    /**
     * @param  list<array{0: string, 1: string}>  $files
     */
    protected function build(Run $run, array $files): void
    {
        $this->step($run, Phase::Build, 0, 120, function () use ($run, $files) {
            $this->event($run, Phase::Build, 'assistant.text', 'Ik volg het plan en begin met de backend.');

            foreach ($files as [$tool, $path]) {
                $this->event($run, Phase::Build, 'tool_use', "{$tool} {$path}", $tool);
            }

            $this->event($run, Phase::Build, 'assistant.text', 'Alles uit het plan is gebouwd.');
            $this->event($run, Phase::Build, 'result', 'success · 24 turns · $0.6125 · 115.8s');
        });

        File::put($run->storagePath('final.diff'), collect($files)
            ->filter(fn (array $file) => $file[0] !== 'Read')
            ->map(fn (array $file) => "diff --git a/{$file[1]} b/{$file[1]}\n+// ...\n")
            ->implode(''));
    }

    protected function checks(Run $run, int $attempt, ?Phase $failing = null): void
    {
        foreach (Phase::checks() as $check) {
            $passed = $check !== $failing;

            $this->step($run, $check, $attempt, 6, function () use ($run, $check, $passed) {
                $this->event($run, $check, 'check.result', sprintf('%s %s (exit %d)', $check->value, $passed ? 'passed' : 'failed', $passed ? 0 : 1));
            }, $passed ? StepStatus::Succeeded : StepStatus::Failed);

            if (! $passed) {
                return;
            }
        }
    }

    /**
     * @param  array{0: string, 1: string}  ...$files
     */
    protected function fix(Run $run, int $attempt, array ...$files): void
    {
        $this->step($run, Phase::Fix, $attempt, 50, function () use ($run, $files) {
            $this->event($run, Phase::Fix, 'assistant.text', 'Ik bekijk de foutmelding van de check en pas de code aan.');

            foreach ($files as [$tool, $path]) {
                $this->event($run, Phase::Fix, 'tool_use', "{$tool} {$path}", $tool);
            }

            $this->event($run, Phase::Fix, 'result', 'success · 7 turns · $0.1420 · 47.1s');
        });
    }

    protected function finish(Run $run, RunStatus $status, string $stopReason, int $fixAttempts = 0, ?Phase $failedCheck = null): void
    {
        $pushed = $status === RunStatus::Succeeded;

        foreach ([Phase::Commit, Phase::Push, Phase::Merge, Phase::Cleanup] as $phase) {
            $skipped = ! $pushed && in_array($phase, [Phase::Push, Phase::Merge], true);

            $this->step($run, $phase, 0, 2, status: $skipped ? StepStatus::Skipped : StepStatus::Succeeded);
        }

        $run->forceFill([
            'status' => $status,
            'stop_reason' => $stopReason,
            'fix_attempts' => $fixAttempts,
            'failed_check' => $failedCheck?->value,
            'pushed' => $pushed,
            'merged' => $pushed,
            'finished_at' => $this->clock,
            'duration_ms' => (int) $run->started_at->diffInMilliseconds($this->clock),
        ])->save();
    }

    protected function step(Run $run, Phase $phase, int $attempt, int $seconds, ?callable $events = null, StepStatus $status = StepStatus::Succeeded): void
    {
        $startedAt = $this->clock;

        $this->event($run, $phase, 'pipeline.phase', $attempt > 0 ? "{$phase->value} (attempt {$attempt})" : $phase->value);

        if ($events !== null) {
            $events();
        }

        $this->clock = $startedAt->addSeconds($seconds);

        $run->steps()->create([
            'phase' => $phase,
            'attempt' => $attempt,
            'status' => $status,
            'started_at' => $startedAt,
            'finished_at' => $this->clock,
            'duration_ms' => $seconds * 1000,
        ]);
    }

    protected function event(Run $run, Phase $phase, string $type, string $summary, ?string $tool = null): void
    {
        $this->clock = $this->clock->addSeconds(3);

        $run->events()->create([
            'phase' => $phase,
            'sequence' => ++$this->sequence,
            'type' => $type,
            'tool' => $tool,
            'summary' => $summary,
            'occurred_at' => $this->clock,
        ]);
    }
}
