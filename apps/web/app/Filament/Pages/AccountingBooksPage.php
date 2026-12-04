<?php

namespace App\Filament\Pages;

use App\Filament\Support\ErpFilamentForm;
use App\Modules\Identity\Infrastructure\Backend;
use App\Modules\Manufacturing\Application\ErpSummaryPresenter;
use App\Modules\Manufacturing\Presentation\ErpController;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

class AccountingBooksPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'accounting';

    protected static ?string $navigationLabel = 'Pembukuan & Akuntansi';

    protected static ?string $title = 'Buku Besar, Laporan Keuangan & Valuasi';

    protected static string | UnitEnum | null $navigationGroup = 'Keuangan & Laporan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.accounting-books';

    public const GROUPS = [
        'Pembukuan & Laporan' => [
            'accounts' => 'Akun (COA)',
            'periods' => 'Periode',
            'journals' => 'Jurnal Umum',
            'trial_balance' => 'Neraca Saldo',
            'income_statement' => 'Laba Rugi',
            'balance_sheet' => 'Posisi Keuangan',
            'cash_flow' => 'Arus Kas',
            'closings' => 'Tutup Buku',
        ],
        'Otomasi, Valuasi & Izin' => [
            'approval_policies' => 'Batas Persetujuan',
            'operators' => 'Izin Operator ERP',
            'posting' => 'Pemetaan Jurnal',
            'posting_events' => 'Antrean Jurnal',
            'valuations' => 'Saldo Awal',
            'valuation_stock' => 'Nilai Persediaan',
            'cost_ledger' => 'Jejak HPP Batch',
            'distribution_costs' => 'Biaya Distribusi',
            'invoice_variances' => 'Selisih Invoice',
            'distribution_settlements' => 'Biaya Pengganti/Retur',
            'consignor_values' => 'Stok Konsinyasi',
            'consignor_ledger' => 'HPP Konsinyasi',
        ],
    ];

    #[Url]
    public ?string $organization = null;

    #[Url]
    public string $section = 'trial_balance';

    #[Url]
    public ?string $period_id = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $erpContext = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        if (! array_key_exists($this->section, ErpController::SECTIONS)) {
            $this->section = 'trial_balance';
        }
        $this->loadContext();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->period_id = null;
        $this->resetPage();
        $this->loadContext();
    }

    public function selectSection(string $sec): void
    {
        if (array_key_exists($sec, ErpController::SECTIONS)) {
            $this->section = $sec;
            $this->resetPage();
            $this->loadContext();
        }
    }

    public function selectPeriod(?string $pid): void
    {
        $this->period_id = $pid ?: null;
        $this->resetPage();
        $this->loadContext();
    }

    public function retryPending(): void
    {
        if ($this->organization && ErpFilamentForm::retryPending($this->organization)) {
            $this->loadContext();
        }
    }

    public function getPendingState(): ?array
    {
        if (! $this->organization) {
            return null;
        }
        $p = session('erp_pending.'.$this->organization);

        return is_array($p) ? $p : null;
    }

    protected function loadContext(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->erpContext = null;
            $this->loadError = 'Gagal memuat daftar organisasi.';

            return;
        }

        $ids = array_column($this->organizations, 'id');
        if (! $this->organization || ! in_array($this->organization, $ids, true)) {
            $center = collect($this->organizations)->first(fn ($o) => ($o['type'] ?? null) === 'center' && ($o['active'] ?? false));
            $this->organization = (string) ($center['id'] ?? $this->organizations[0]['id'] ?? '');
        }
        if ($this->organization === '') {
            return;
        }

        try {
            $query = array_filter([
                'section' => $this->section,
                'period_id' => $this->period_id,
            ]);
            $c = $api->request('GET', "organizations/{$this->organization}/erp/context", $query)->json();
            abort_unless(
                is_array($c)
                && ($c['organization_id'] ?? null) === $this->organization
                && ($c['section'] ?? null) === $this->section
                && (($c['can_manage'] ?? false) === true || ($c['can_operate'] ?? false) === true)
                && is_array($c['data'] ?? null),
                503,
            );
            foreach ($c['data'] as $row) {
                abort_unless(($row['organization_id'] ?? null) === $this->organization && is_string($row['id'] ?? null), 503);
            }
            $this->erpContext = $c;
        } catch (\Throwable) {
            $this->erpContext = null;
            $this->loadError = 'Bagian pembukuan & akuntansi hanya tersedia untuk Owner/Admin organisasi Pusat.';
        }
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        if ($this->organization && ($this->erpContext['can_manage'] ?? false)) {
            $actions[] = Action::make('sync_journals_now')
                ->label('Sinkronkan Jurnal Sekarang')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Sinkronkan Jurnal Sumber ke Buku Besar')
                ->modalDescription('Memproses seluruh antrean transaksi (POS, Belanja, Produksi, Retail Frozen, Pre-Order, Utilitas) langsung menjadi jurnal posted agar Neraca Saldo & Laba Rugi langsung terbarui.')
                ->action(function (): void {
                    try {
                        $res = app(Backend::class)->request('POST', "organizations/{$this->organization}/erp/sync_journals", [
                            'operation_id' => (string) Str::uuid(),
                            'note' => 'Sinkronisasi manual 1-klik dari Panel Filament',
                        ])->json('data');
                        Notification::make()
                            ->title('Jurnal berhasil disinkronkan')
                            ->body('Diposting: '.((int) ($res['posted'] ?? 0)).' · Menunggu: '.((int) ($res['remaining_pending'] ?? 0)).' · Perlu review: '.((int) ($res['review_required'] ?? 0)))
                            ->success()
                            ->send();
                        $this->loadContext();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Gagal menyinkronkan jurnal')->body($e->getMessage())->danger()->send();
                    }
                });
        }
        $forms = is_array($this->erpContext['forms'] ?? null) ? $this->erpContext['forms'] : [];
        foreach ($forms as $idx => $form) {
            if (! in_array($form['operation'] ?? null, ErpController::ACTIONS, true)) {
                continue;
            }
            $actions[] = Action::make('acc_create_'.$idx)
                ->label('+ '.$form['label'])
                ->icon(Heroicon::OutlinedPlusCircle)
                ->modalHeading($form['label'])
                ->modalSubmitActionLabel('Konfirmasi & Kirim')
                ->schema(fn (): array => ErpFilamentForm::schema($form))
                ->disabled(fn (): bool => $this->getPendingState() !== null)
                ->action(function (array $data) use ($form): void {
                    if ($this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                        $this->loadContext();
                    }
                });
        }

        return $actions;
    }

    protected function rowFormsById(string $rowId): array
    {
        foreach ($this->erpContext['data'] ?? [] as $row) {
            if (($row['id'] ?? null) === $rowId && is_array($row['forms'] ?? null)) {
                return $row['forms'];
            }
        }

        return [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                if (! is_array($this->erpContext['data'] ?? null)) {
                    return [];
                }
                $out = [];
                foreach ($this->erpContext['data'] as $row) {
                    $info = ErpSummaryPresenter::present($row, $this->section);
                    $id = (string) $row['id'];
                    $details = collect($info['pairs'])
                        ->map(fn ($p) => $p['label'].': '.$p['value'])
                        ->implode(' | ');
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'title' => $info['title'],
                        'subtitle' => $info['subtitle'],
                        'details' => $details !== '' ? $details : '-',
                        'status_label' => $info['status']['label'],
                        'status_tone' => $info['status']['tone'],
                        'forms_count' => count($row['forms'] ?? []),
                        'primary_action_label' => (string) ($row['forms'][0]['label'] ?? 'Tindakan'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Akun / Dokumen')
                    ->description(fn (array $record): ?string => $record['subtitle'] !== '' ? $record['subtitle'] : null)
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('details')
                    ->label('Nominal & Rincian')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['status_tone']) {
                        'success' => 'success',
                        'warning' => 'warning',
                        'danger' => 'danger',
                        'info' => 'info',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('row_primary')
                    ->label(fn (array $record): string => $record['primary_action_label'])
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->modalHeading(fn (array $record): string => $record['primary_action_label'].' · '.$record['title'])
                    ->modalSubmitActionLabel('Konfirmasi & Kirim')
                    ->schema(function (array $record): array {
                        $form = $this->rowFormsById($record['id'])[0] ?? null;

                        return $form ? ErpFilamentForm::schema($form) : [];
                    })
                    ->disabled(fn (): bool => $this->getPendingState() !== null)
                    ->action(function (array $record, array $data): void {
                        $form = $this->rowFormsById($record['id'])[0] ?? null;
                        if ($form && $this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                            $this->loadContext();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['forms_count'] > 0),
                Action::make('row_more')
                    ->label('Aksi Lain')
                    ->color('gray')
                    ->modalHeading(fn (array $record): string => 'Tindakan Lain · '.$record['title'])
                    ->schema(function (array $record): array {
                        $forms = array_slice($this->rowFormsById($record['id']), 1);
                        if (count($forms) === 1) {
                            return ErpFilamentForm::schema($forms[0]);
                        }
                        $opts = [];
                        foreach ($forms as $f) {
                            $opts[$f['key']] = $f['label'];
                        }

                        return [
                            Select::make('__selected_form_key')->label('Pilih Tindakan')->options($opts)->required()->live(),
                            ...collect($forms)->flatMap(fn ($f) => collect(ErpFilamentForm::schema($f))
                                ->map(fn ($c) => $c->visible(fn ($get): bool => $get('__selected_form_key') === $f['key']))
                            )->all(),
                        ];
                    })
                    ->disabled(fn (): bool => $this->getPendingState() !== null)
                    ->action(function (array $record, array $data): void {
                        $forms = array_slice($this->rowFormsById($record['id']), 1);
                        $form = count($forms) === 1
                            ? $forms[0]
                            : collect($forms)->firstWhere('key', $data['__selected_form_key'] ?? '');
                        if ($form && $this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                            $this->loadContext();
                        }
                    })
                    ->visible(fn (array $record): bool => $record['forms_count'] > 1),
            ])
            ->emptyStateHeading('Belum ada catatan pada bagian akuntansi ini')
            ->emptyStateDescription('Gunakan tombol aksi di kanan atas untuk membuat akun, periode, atau jurnal.');
    }
}
