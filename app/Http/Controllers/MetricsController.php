<?php

namespace App\Http\Controllers;

use App\Enums\Phase;
use App\Enums\RunDifficulty;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Models\Run;
use App\Models\RunStep;
use App\Support\Duration;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * How well the pipeline does on its own: success rate, how often the fix
 * loop repairs a failing check, and where runs go wrong, per difficulty.
 *
 * Only judged runs count: runs that are still busy, were stopped by hand or
 * ran into the Claude usage limit say nothing about the agent.
 */
class MetricsController extends Controller
{
    public function __invoke(): Response
    {
        $finished = Run::query()
            ->whereNotIn('status', [RunStatus::Pending, RunStatus::Running, RunStatus::Paused])
            ->get();

        $hitUsageLimit = $finished->whereIn('id', Run::query()
            ->where('status', RunStatus::Error)
            ->whereRelation('events', fn ($query) => $query->where('type', 'rate_limit')->where('summary', 'like', 'rejected%'))
            ->pluck('id'));
        $aborted = $finished->where('status', RunStatus::Aborted);
        $judged = $finished->diff($hitUsageLimit)->diff($aborted);

        $groups = collect([['key' => 'all', 'runs' => $judged]]);

        foreach (RunDifficulty::cases() as $difficulty) {
            $groups->push(['key' => $difficulty->value, 'runs' => $judged->where('difficulty', $difficulty)]);
        }

        return Inertia::render('metrics/index', [
            'groups' => $groups->map(fn (array $group) => ['key' => $group['key'], ...$this->summarize($group['runs'])])->all(),
            'checkFailures' => $this->checkFailures($judged),
            'stopReasons' => $judged
                ->reject(fn (Run $run) => $run->status === RunStatus::Succeeded)
                ->countBy(fn (Run $run) => $run->stop_reason ?? 'unknown')
                ->sortDesc()
                ->map(fn (int $count, string $reason) => ['reason' => $reason, 'count' => $count])
                ->values()
                ->all(),
            'excluded' => [
                'usage_limit' => $hitUsageLimit->count(),
                'aborted' => $aborted->count(),
            ],
        ]);
    }

    /**
     * @param  Collection<int, Run>  $runs
     * @return array{runs: int, succeeded: int, first_try: int, needed_fix: int, fixed: int, success_rate: ?int, first_try_rate: ?int, fix_rate: ?int, average_duration: string, average_cost_usd: ?float}
     */
    protected function summarize(Collection $runs): array
    {
        $succeeded = $runs->where('status', RunStatus::Succeeded);
        $neededFix = $runs->where('fix_attempts', '>', 0);
        $fixed = $neededFix->where('status', RunStatus::Succeeded);
        $averageDuration = $runs->whereNotNull('duration_ms')->avg('duration_ms');

        return [
            'runs' => $runs->count(),
            'succeeded' => $succeeded->count(),
            'first_try' => $succeeded->where('fix_attempts', 0)->count(),
            'needed_fix' => $neededFix->count(),
            'fixed' => $fixed->count(),
            'success_rate' => $this->percentage($succeeded->count(), $runs->count()),
            'first_try_rate' => $this->percentage($succeeded->where('fix_attempts', 0)->count(), $runs->count()),
            'fix_rate' => $this->percentage($fixed->count(), $neededFix->count()),
            'average_duration' => Duration::format($averageDuration === null ? null : (int) $averageDuration),
            'average_cost_usd' => $runs->isEmpty() ? null : round((float) $runs->avg('cost_usd'), 2),
        ];
    }

    /**
     * How often each check failed, counting every attempt, so a check the
     * fix loop had to repair counts too.
     *
     * @param  Collection<int, Run>  $runs
     * @return list<array{check: string, count: int}>
     */
    protected function checkFailures(Collection $runs): array
    {
        $counts = RunStep::query()
            ->whereIn('run_id', $runs->pluck('id'))
            ->where('status', StepStatus::Failed)
            ->whereIn('phase', Phase::checks())
            ->get()
            ->countBy(fn (RunStep $step) => $step->phase->value);

        return array_map(
            fn (Phase $check) => ['check' => $check->value, 'count' => $counts->get($check->value, 0)],
            Phase::checks(),
        );
    }

    protected function percentage(int $part, int $total): ?int
    {
        return $total === 0 ? null : (int) round($part / $total * 100);
    }
}
