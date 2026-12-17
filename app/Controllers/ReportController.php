<?php
declare(strict_types=1);

namespace HealthAlpha\Controllers;

use HealthAlpha\Core\Auth;
use HealthAlpha\Core\Database;
use HealthAlpha\Core\Response;
use HealthAlpha\Services\ReportService;
use HealthAlpha\Services\SlaCalculator;

final class ReportController
{
    public static function sla(array $params): void
    {
        $wsId = (int)$params['id'];
        Auth::requireWorkspaceAccess($wsId, 'report.export');
        $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
        $format = strtolower((string)($_GET['format'] ?? 'json'));

        $stmt = Database::getConnection()->prepare('SELECT * FROM workspaces WHERE id = :ws LIMIT 1');
        $stmt->execute(['ws' => $wsId]);
        $workspace = $stmt->fetch();
        if (!$workspace) {
            Response::json(['error' => 'Workspace not found'], 404);
        }

        $sla = SlaCalculator::getWorkspaceSummary($wsId, $days);

        if ($format === 'csv') {
            Auth::audit('report.export_csv', 'workspace', (string)$wsId, ['days' => $days], $wsId);
            $csv = ReportService::generateCsv($workspace, $sla);
            Response::download($csv, "healthalpha-sla-{$workspace['slug']}-{$days}d.csv", 'text/csv; charset=utf-8');
        }

        if ($format === 'pdf') {
            Auth::audit('report.export_pdf', 'workspace', (string)$wsId, ['days' => $days], $wsId);
            $pdf = ReportService::generatePdf($workspace, $sla);
            Response::download($pdf, "healthalpha-sla-{$workspace['slug']}-{$days}d.pdf", 'application/pdf');
        }

        Response::json(['workspace' => $workspace, 'sla' => $sla]);
    }
}
