<?php

namespace App\Modules\Manufacturing\Application;

final class ErpSummaryPresenter
{
    public static function steps(): array
    {
        return [
            ['key' => 'materials', 'num' => '1', 'title' => 'Bahan Baku', 'desc' => 'Master bahan, satuan & batas minimum'],
            ['key' => 'suppliers', 'num' => '2', 'title' => 'Pemasok', 'desc' => 'Data pemasok & kontak pembelian'],
            ['key' => 'purchases', 'num' => '3', 'title' => 'Beli Bahan', 'desc' => 'PO pembelian, terima stok & bayar'],
            ['key' => 'lots', 'num' => '4', 'title' => 'QC Lot', 'desc' => 'Pemeriksaan mutu lot bahan masuk'],
            ['key' => 'recipes', 'num' => '5', 'title' => 'Resep', 'desc' => 'Komposisi takaran & hasil kemasan'],
            ['key' => 'productions', 'num' => '6', 'title' => 'Produksi & QC', 'desc' => 'Proses masak & rilis stok siap jual'],
        ];
    }

    public static function monitors(): array
    {
        return [
            'counts' => 'Review Opname',
            'planning' => 'Kebutuhan Bahan',
            'ledger' => 'Pergerakan Bahan',
            'report' => 'Biaya Produksi / HPP',
            'trace' => 'Telusur Lot ke Hasil',
        ];
    }

    public static function present(array $row, string $section = ''): array
    {
        $rawSummary = trim((string) ($row['summary'] ?? ''));
        $lines = $rawSummary === '' ? [] : preg_split('/\r?\n/', $rawSummary);

        $pairs = [];
        $fallbackTitle = null;
        $statusText = isset($row['status']) && is_string($row['status']) ? $row['status'] : null;

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            if ($fallbackTitle === null) {
                $fallbackTitle = $line;
            }
            foreach (explode(';', $line) as $segment) {
                $segment = trim($segment);
                if ($segment === '') {
                    continue;
                }
                if (str_contains($segment, ':')) {
                    [$k, $v] = array_map('trim', explode(':', $segment, 2));
                    if ($k !== '' && $v !== '') {
                        if (mb_strtolower($k) === 'status' && $statusText === null) {
                            $statusText = $v;
                        }
                        $pairs[] = ['label' => $k, 'value' => $v];

                        continue;
                    }
                }
                $pairs[] = ['label' => 'Info', 'value' => $segment];
            }
        }

        $title = $row['name']
            ?? $row['title']
            ?? $row['number']
            ?? $row['material_name']
            ?? $row['batch_code']
            ?? ($pairs[0]['value'] ?? $fallbackTitle ?? ($row['id'] ?? 'Data ERP'));

        $subtitleParts = array_values(array_filter([
            $row['code'] ?? null,
            (isset($row['batch_code']) && $row['batch_code'] !== $title) ? 'Lot '.$row['batch_code'] : null,
            isset($row['version']) ? 'v'.$row['version'] : null,
        ]));

        $status = self::resolveStatus($row, $statusText, $rawSummary);
        $dualControl = self::requiresDualControl($row['forms'] ?? []);

        return [
            'title' => (string) $title,
            'subtitle' => implode(' · ', $subtitleParts),
            'status' => $status,
            'pairs' => $pairs,
            'dual_control' => $dualControl,
        ];
    }

    private static function resolveStatus(array $row, ?string $statusText, string $rawSummary): array
    {
        if (($row['blocked'] ?? false) === true || str_contains(mb_strtolower($rawSummary), 'diblokir: ya')) {
            return ['label' => 'Diblokir', 'tone' => 'danger'];
        }

        $candidate = mb_strtolower((string) ($statusText ?? ''));
        if ($candidate !== '') {
            return match ($candidate) {
                'approved', 'posted', 'released', 'completed', 'active', 'received' => ['label' => ucfirst($statusText), 'tone' => 'success'],
                'planned', 'pending', 'draft', 'quarantined', 'open', 'submitted' => ['label' => ucfirst($statusText), 'tone' => 'warning'],
                'rejected', 'cancelled', 'closed', 'void', 'inactive' => ['label' => ucfirst($statusText), 'tone' => 'danger'],
                default => ['label' => ucfirst($statusText), 'tone' => 'info'],
            };
        }

        $lower = mb_strtolower($rawSummary);
        if (str_contains($lower, 'diizinkan')) {
            return ['label' => 'Aktif', 'tone' => 'success'];
        }
        if (str_contains($lower, 'dicabut')) {
            return ['label' => 'Dicabut', 'tone' => 'danger'];
        }
        if (isset($row['quarantined_quantity']) && (int) $row['quarantined_quantity'] > 0 && (int) ($row['usable_quantity'] ?? 0) === 0) {
            return ['label' => 'Karantina QC', 'tone' => 'warning'];
        }

        return ['label' => 'Tercatat', 'tone' => 'neutral'];
    }

    private static function requiresDualControl(array $forms): bool
    {
        foreach ($forms as $form) {
            $op = (string) ($form['operation'] ?? '');
            if (in_array($op, ['purchase_decide', 'count_decide', 'production_quality', 'journal_decide', 'closing_decide', 'posting_decide', 'value_decide', 'missing_decide'], true)) {
                return true;
            }
        }

        return false;
    }
}
