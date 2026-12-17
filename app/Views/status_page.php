<?php
use HealthAlpha\Core\Security;
$downCount = 0;
$degradedCount = 0;
foreach ($monitors as $m) {
    if ($m['current_status'] === 'down') $downCount++;
    elseif ($m['current_status'] === 'degraded') $degradedCount++;
}
$bannerBg = $downCount > 0 ? 'bg-rose-500/15 border-rose-500/40 text-rose-300' : ($degradedCount > 0 ? 'bg-amber-500/15 border-amber-500/40 text-amber-300' : 'bg-emerald-500/15 border-emerald-500/40 text-emerald-300');
$bannerTitle = $downCount > 0 ? "{$downCount} Component(s) Experiencing Outage" : ($degradedCount > 0 ? 'Partial Performance Degradation' : 'All Systems Operational');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($page['title']) ?> | HealthAlpha Status</title>
    <script src="/assets/vendor/tailwind.min.js"></script>
    <style>
        body { background: #0b1120; color: #e2e8f0; font-family: Inter, system-ui, -apple-system, sans-serif; }
    </style>
</head>
<body class="min-h-screen antialiased">
    <div class="max-w-5xl mx-auto px-4 sm:px-6 py-10">
        <header class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-8 border-b border-slate-800">
            <div>
                <div class="inline-flex items-center gap-2 text-xs font-semibold tracking-wider uppercase text-sky-400 mb-2">
                    <span class="w-2.5 h-2.5 rounded-full bg-sky-400"></span>
                    HealthAlpha Private Limited &bull; <?= Security::e($page['workspace_name']) ?>
                </div>
                <h1 class="text-2xl sm:text-3xl font-bold text-white"><?= Security::e($page['title']) ?></h1>
                <?php if (!empty($page['description'])): ?>
                    <p class="text-sm text-slate-400 mt-1"><?= Security::e($page['description']) ?></p>
                <?php endif; ?>
            </div>
            <a href="/" class="inline-flex items-center px-3.5 py-2 rounded-lg bg-slate-800 hover:bg-slate-700 text-xs font-medium text-slate-200 border border-slate-700">
                &larr; Open Platform
            </a>
        </header>

        <div class="my-8 p-5 rounded-xl border <?= $bannerBg ?> flex items-center justify-between">
            <div class="flex items-center gap-3">
                <span class="w-3 h-3 rounded-full <?= $downCount > 0 ? 'bg-rose-400 animate-pulse' : ($degradedCount > 0 ? 'bg-amber-400' : 'bg-emerald-400') ?>"></span>
                <span class="text-lg font-semibold"><?= Security::e($bannerTitle) ?></span>
            </div>
            <span class="text-xs opacity-80">Updated <?= date('d M Y, H:i') ?> IST</span>
        </div>

        <section class="space-y-4">
            <h2 class="text-sm font-semibold uppercase tracking-wider text-slate-400">Component Uptime (Last 30 Days)</h2>
            <?php foreach ($monitors as $m):
                $st = $m['current_status'];
                $badge = match($st) {
                    'up' => 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30',
                    'down' => 'bg-rose-500/15 text-rose-400 border-rose-500/30',
                    'degraded' => 'bg-amber-500/15 text-amber-400 border-amber-500/30',
                    default => 'bg-slate-700/50 text-slate-300 border-slate-600',
                };
            ?>
            <div class="bg-slate-900/90 border border-slate-800 rounded-xl p-5">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <div>
                        <h3 class="font-semibold text-white"><?= Security::e($m['name']) ?></h3>
                        <p class="text-xs text-slate-400 font-mono mt-0.5"><?= Security::e($m['method']) ?> <?= Security::e($m['url']) ?></p>
                    </div>
                    <div class="flex items-center gap-3">
                        <span class="text-sm font-semibold text-slate-200"><?= number_format((float)$m['uptime_30d'], 2) ?>% uptime</span>
                        <span class="px-2.5 py-1 rounded-full text-xs font-semibold border uppercase <?= $badge ?>"><?= Security::e($st) ?></span>
                    </div>
                </div>
                <div class="grid grid-cols-30 gap-1" style="grid-template-columns: repeat(30, minmax(0, 1fr));">
                    <?php foreach ($m['bars'] as $bar):
                        $barCls = match($bar['state']) {
                            'up' => 'bg-emerald-500 hover:bg-emerald-400',
                            'degraded' => 'bg-amber-500 hover:bg-amber-400',
                            'down' => 'bg-rose-500 hover:bg-rose-400',
                            default => 'bg-slate-700/60 hover:bg-slate-600',
                        };
                        $tip = $bar['date'] . ': ' . ($bar['pct'] !== null ? $bar['pct'] . '% (' . $bar['checks'] . ' checks)' : 'No checks');
                    ?>
                        <div class="h-7 rounded-sm <?= $barCls ?> transition-colors" title="<?= Security::e($tip) ?>"></div>
                    <?php endforeach; ?>
                </div>
                <div class="flex justify-between text-[11px] text-slate-500 mt-2">
                    <span>30 days ago</span>
                    <span>Today</span>
                </div>
            </div>
            <?php endforeach; ?>
        </section>

        <section class="mt-10">
            <h2 class="text-sm font-semibold uppercase tracking-wider text-slate-400 mb-4">Recent Incident History</h2>
            <div class="space-y-3">
                <?php if (empty($incidents)): ?>
                    <div class="bg-slate-900/70 border border-slate-800 rounded-xl p-5 text-sm text-slate-400">No recent incidents reported.</div>
                <?php else: foreach ($incidents as $inc): ?>
                    <div class="bg-slate-900/90 border border-slate-800 rounded-xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-mono text-sky-400"><?= Security::e($inc['incident_code']) ?></span>
                                <span class="font-medium text-white text-sm"><?= Security::e($inc['monitor_name']) ?></span>
                            </div>
                            <p class="text-xs text-slate-400 mt-1"><?= Security::e((string)($inc['root_cause_note'] ?: $inc['failure_summary'])) ?></p>
                        </div>
                        <div class="text-right">
                            <span class="px-2 py-0.5 rounded text-xs font-semibold uppercase <?= $inc['status'] === 'resolved' ? 'bg-emerald-500/15 text-emerald-400' : 'bg-rose-500/15 text-rose-400' ?>">
                                <?= Security::e($inc['status']) ?>
                            </span>
                            <div class="text-[11px] text-slate-500 mt-1"><?= Security::e($inc['started_at']) ?></div>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </section>

        <footer class="mt-12 pt-6 border-t border-slate-800 text-xs text-slate-500 flex justify-between">
            <span>Powered by HealthAlpha API Monitoring &amp; Testing Platform</span>
            <span><?= (int)$page['is_public'] === 1 ? 'Public Status Board' : 'Internal Status Board' ?></span>
        </footer>
    </div>
</body>
</html>
