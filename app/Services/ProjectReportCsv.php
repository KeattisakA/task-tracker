<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectReport;
use App\Models\User;
use RuntimeException;

class ProjectReportCsv
{
    public function render(Project $project, User $viewer): string
    {
        $generatedAt = now();
        $counts = $project->tasks()->visibleTo($viewer)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) AS todo', ['todo'])
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) AS doing', ['doing'])
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) AS done', ['done'])
            ->selectRaw('COUNT(CASE WHEN status <> ? AND due_date < ? THEN 1 END) AS overdue', [
                'done', $generatedAt->toDateString(),
            ])->firstOrFail();

        $summary = [
            'project_id' => $project->id,
            'project_name' => $this->spreadsheetText($project->name),
            'generated_at' => $generatedAt->toIso8601String(),
            'scope' => ProjectReport::coversWholeProject($project, $viewer) ? 'project' : 'assigned',
            'total' => $counts->total,
            'todo' => $counts->todo,
            'doing' => $counts->doing,
            'done' => $counts->done,
            'overdue' => $counts->overdue,
            'completion_percent' => $counts->total ? round(100 * $counts->done / $counts->total, 2) : 0,
        ];

        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Cannot create the CSV stream.');
        }

        try {
            foreach ([array_keys($summary), array_values($summary)] as $row) {
                if (fputcsv($stream, $row, ',', '"', '', "\r\n") === false) {
                    throw new RuntimeException('Cannot write the CSV row.');
                }
            }

            $csv = stream_get_contents($stream, offset: 0);
            if ($csv === false) {
                throw new RuntimeException('Cannot read the CSV stream.');
            }

            return "\xEF\xBB\xBF".$csv;
        } finally {
            fclose($stream);
        }
    }

    private function spreadsheetText(string $name): string
    {
        return preg_match('/^[\s\p{C}]*[=+@\-＝＋＠－]/u', $name) ? "'".$name : $name;
    }
}
