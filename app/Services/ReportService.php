<?php
declare(strict_types=1);

namespace HealthAlpha\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use HealthAlpha\Core\Security;

final class ReportService
{
    public static function generateCsv(array $workspace, array $slaData): string
    {
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['HealthAlpha Private Limited - SLA & Audit Report']);
        fputcsv($fp, ['Workspace', $workspace['name'], 'Window (Days)', $slaData['days'], 'Generated At', $slaData['generated_at']]);
        fputcsv($fp, []);
        fputcsv($fp, ['Monitor', 'Method', 'URL', 'Status', 'Checks', 'Failed', 'Uptime %', 'Avg (ms)', 'P50 (ms)', 'P95 (ms)', 'P99 (ms)', 'Incidents', 'MTTD (s)', 'MTTR (s)', 'SSL Days']);

        foreach ($slaData['monitors'] as $m) {
            fputcsv($fp, [
                $m['name'], $m['method'], $m['url'], strtoupper($m['current_status']),
                $m['total_checks'], $m['failed_checks'], number_format($m['uptime_pct'], 3) . '%',
                $m['avg_ms'], $m['p50_ms'], $m['p95_ms'], $m['p99_ms'],
                $m['incidents_count'], $m['mttd_sec'], $m['mttr_sec'],
                $m['ssl_expiry_days'] ?? 'N/A',
            ]);
        }

        fputcsv($fp, []);
        fputcsv($fp, ['Recent SLA Breach Logs']);
        fputcsv($fp, ['Timestamp', 'Monitor', 'HTTP Status', 'Latency (ms)', 'Failure Reason']);
        foreach ($slaData['breaches'] as $b) {
            fputcsv($fp, [$b['checked_at'], $b['monitor_name'], $b['status_code'], $b['total_ms'], $b['failure_reason']]);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);
        return $csv ?: '';
    }

    public static function generatePdf(array $workspace, array $slaData): string
    {
        $rowsHtml = '';
        foreach ($slaData['monitors'] as $m) {
            $statusColor = $m['current_status'] === 'up' ? '#059669' : ($m['current_status'] === 'down' ? '#dc2626' : '#d97706');
            $rowsHtml .= sprintf(
                '<tr><td>%s</td><td>%s</td><td style="color:%s;font-weight:bold;">%s</td><td>%d</td><td>%.3f%%</td><td>%.1f</td><td>%.1f</td><td>%.1f</td><td>%ds</td><td>%ds</td></tr>',
                Security::e($m['name']),
                Security::e($m['method']),
                $statusColor,
                strtoupper($m['current_status']),
                $m['total_checks'],
                $m['uptime_pct'],
                $m['p50_ms'],
                $m['p95_ms'],
                $m['p99_ms'],
                (int)$m['mttd_sec'],
                (int)$m['mttr_sec']
            );
        }

        $breachHtml = '';
        foreach (array_slice($slaData['breaches'], 0, 25) as $b) {
            $breachHtml .= sprintf(
                '<tr><td>%s</td><td>%s</td><td>%d</td><td>%.1f ms</td><td>%s</td></tr>',
                Security::e($b['checked_at']),
                Security::e($b['monitor_name']),
                (int)$b['status_code'],
                (float)$b['total_ms'],
                Security::e((string)$b['failure_reason'])
            );
        }
        if ($breachHtml === '') {
            $breachHtml = '<tr><td colspan="5" style="text-align:center;color:#64748b;">Zero SLA breaches recorded in selected window.</td></tr>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #0f172a; margin: 24px; }
            .header { border-bottom: 3px solid #0284c7; padding-bottom: 12px; margin-bottom: 18px; }
            .brand { font-size: 10px; color: #0284c7; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
            h1 { font-size: 20px; margin: 4px 0; color: #0f172a; }
            .meta { color: #475569; font-size: 10px; }
            h2 { font-size: 13px; margin: 18px 0 8px; color: #0f172a; border-left: 3px solid #0284c7; padding-left: 8px; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
            th { background: #0f172a; color: #ffffff; text-align: left; padding: 6px 8px; font-size: 10px; }
            td { border-bottom: 1px solid #e2e8f0; padding: 6px 8px; font-size: 10px; }
            tr:nth-child(even) td { background: #f8fafc; }
            .footer { margin-top: 24px; font-size: 9px; color: #64748b; border-top: 1px solid #e2e8f0; padding-top: 8px; }
        </style></head><body>
            <div class="header">
                <div class="brand">HealthAlpha Private Limited &bull; API Monitoring &amp; Testing Platform</div>
                <h1>SLA Compliance &amp; Audit Report</h1>
                <div class="meta">Workspace: <strong>' . Security::e($workspace['name']) . '</strong> | Reporting Window: Last ' . (int)$slaData['days'] . ' Days | Generated: ' . Security::e($slaData['generated_at']) . ' IST</div>
            </div>
            <h2>Monitor Availability, Latency Percentiles &amp; Incident Metrics</h2>
            <table>
                <thead><tr><th>Monitor</th><th>Method</th><th>Status</th><th>Checks</th><th>Uptime %</th><th>P50 (ms)</th><th>P95 (ms)</th><th>P99 (ms)</th><th>MTTD</th><th>MTTR</th></tr></thead>
                <tbody>' . $rowsHtml . '</tbody>
            </table>
            <h2>Recent Breach &amp; Failure Audit Trail</h2>
            <table>
                <thead><tr><th>Checked At</th><th>Monitor</th><th>HTTP Code</th><th>Latency</th><th>Failure Reason</th></tr></thead>
                <tbody>' . $breachHtml . '</tbody>
            </table>
            <div class="footer">Confidential &mdash; Generated automatically by HealthAlpha API Monitoring &amp; Testing Platform (SRS v1.0).</div>
        </body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        return $dompdf->output();
    }
}
