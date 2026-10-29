import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';

type Group = {
    key: string;
    runs: number;
    succeeded: number;
    first_try: number;
    needed_fix: number;
    fixed: number;
    success_rate: number | null;
    first_try_rate: number | null;
    fix_rate: number | null;
    average_duration: string;
    average_cost_usd: number | null;
};

type Props = {
    groups: Group[];
    checkFailures: { check: string; count: number }[];
    stopReasons: { reason: string; count: number }[];
    excluded: { usage_limit: number; aborted: number };
};

const groupLabels: Record<string, string> = {
    all: 'Alle runs',
    easy: 'Makkelijk',
    medium: 'Middel',
    hard: 'Moeilijk',
    extreme: 'Extreem',
};

const stopReasonLabels: Record<string, string> = {
    repeated_failure: 'Fix loste de fout niet op',
    max_fix_attempts: 'Maximaal aantal fixes bereikt',
    plan_missing: 'Geen plan gemaakt',
    agent_timeout: 'Agent te traag',
    agent_error: 'Fout bij de agent',
    exception: 'Fout in de pipeline',
    launch_failed: 'Kon niet starten',
};

export default function MetricsIndex({
    groups,
    checkFailures,
    stopReasons,
    excluded,
}: Props) {
    const [all] = groups;

    return (
        <AppLayout title="Metrics">
            <h1 className="text-2xl font-semibold">Metrics</h1>

            <div className="grid gap-4 sm:grid-cols-3">
                <Tile
                    label="Zelfstandig geslaagd"
                    rate={all.success_rate}
                    detail={`${all.succeeded} van ${all.runs} runs`}
                />
                <Tile
                    label="In één keer goed"
                    rate={all.first_try_rate}
                    detail={`${all.first_try} van ${all.runs} runs`}
                />
                <Tile
                    label="Gerepareerd door de fix-loop"
                    rate={all.fix_rate}
                    detail={`${all.fixed} van ${all.needed_fix} runs met een falende check`}
                />
            </div>

            <section className="space-y-3">
                <h2 className="text-xl font-semibold">Per moeilijkheid</h2>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead />
                            <TableHead className="text-right">Runs</TableHead>
                            <TableHead className="text-right">
                                Geslaagd
                            </TableHead>
                            <TableHead className="text-right">
                                In één keer
                            </TableHead>
                            <TableHead className="text-right">
                                Gerepareerd
                            </TableHead>
                            <TableHead className="text-right">
                                Gem. duur
                            </TableHead>
                            <TableHead className="text-right">
                                Gem. kosten
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {groups.map((group) => (
                            <TableRow key={group.key}>
                                <TableCell className="font-medium">
                                    {groupLabels[group.key] ?? group.key}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {group.runs}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {ratio(
                                        group.success_rate,
                                        group.succeeded,
                                        group.runs,
                                    )}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {ratio(
                                        group.first_try_rate,
                                        group.first_try,
                                        group.runs,
                                    )}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {ratio(
                                        group.fix_rate,
                                        group.fixed,
                                        group.needed_fix,
                                    )}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {group.average_duration}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {group.average_cost_usd === null
                                        ? '–'
                                        : `$${group.average_cost_usd.toFixed(2)}`}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </section>

            <div className="flex flex-wrap gap-8">
                <section className="min-w-60 flex-1 space-y-3">
                    <h2 className="text-xl font-semibold">
                        Welke check faalt
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Elke mislukte poging telt, ook als de fix-loop het
                        daarna oploste.
                    </p>
                    <Counts
                        rows={checkFailures.map((row) => ({
                            label: row.check,
                            count: row.count,
                        }))}
                    />
                </section>

                <section className="min-w-60 flex-1 space-y-3">
                    <h2 className="text-xl font-semibold">Waarom mislukt</h2>
                    {stopReasons.length === 0 ? (
                        <p className="text-muted-foreground">
                            Nog geen mislukte runs.
                        </p>
                    ) : (
                        <Counts
                            rows={stopReasons.map((row) => ({
                                label:
                                    stopReasonLabels[row.reason] ?? row.reason,
                                count: row.count,
                            }))}
                        />
                    )}
                </section>
            </div>

            {(excluded.usage_limit > 0 || excluded.aborted > 0) && (
                <p className="text-sm text-muted-foreground">
                    Niet meegeteld: {excluded.usage_limit} run(s) gestopt door
                    de Claude-limiet en {excluded.aborted} run(s) met de hand
                    gestopt. Die zeggen niets over de agent.
                </p>
            )}
        </AppLayout>
    );
}

function Tile({
    label,
    rate,
    detail,
}: {
    label: string;
    rate: number | null;
    detail: string;
}) {
    return (
        <div className="space-y-1 rounded-md border p-4">
            <p className="text-sm text-muted-foreground">{label}</p>
            <p className="text-3xl font-semibold tabular-nums">
                {rate === null ? '–' : `${rate}%`}
            </p>
            <p className="text-sm text-muted-foreground">{detail}</p>
        </div>
    );
}

function Counts({ rows }: { rows: { label: string; count: number }[] }) {
    return (
        <Table>
            <TableBody>
                {rows.map((row) => (
                    <TableRow key={row.label}>
                        <TableCell>{row.label}</TableCell>
                        <TableCell className="text-right tabular-nums">
                            {row.count}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function ratio(rate: number | null, part: number, total: number): string {
    return rate === null ? '–' : `${rate}% (${part}/${total})`;
}
