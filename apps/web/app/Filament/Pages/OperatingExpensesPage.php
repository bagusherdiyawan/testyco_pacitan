<?php

namespace App\Filament\Pages;

use App\Filament\Support\ErpFilamentForm;
use App\Modules\Identity\Infrastructure\Backend;
use App\Modules\Manufacturing\Application\ErpSummaryPresenter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;
use UnitEnum;

class OperatingExpensesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'expenses';

    protected static ?string $navigationLabel = 'Biaya Operasional & Jurnal';

    protected static ?string $title = 'Biaya Operasional & Pembukuan';

    protected static string | UnitEnum | null $navigationGroup = 'Keuangan & Laporan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.operating-expenses';

    #[Url]
    public ?string $organization = null;

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<string, mixed>|null */
    public ?array $journalContext = null;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadContext();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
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
            $this->journalContext = null;
            $this->loadError = 'Gagal memuat daftar organisasi.';

            return;
        }

        $orgIds = array_column($this->organizations, 'id');
        if (! $this->organization || ! in_array($this->organization, $orgIds, true)) {
            $center = collect($this->organizations)->first(fn ($o) => ($o['type'] ?? null) === 'center' && ($o['active'] ?? false));
            $this->organization = (string) ($center['id'] ?? $this->organizations[0]['id'] ?? '');
        }
        if ($this->organization === '') {
            $this->journalContext = null;

            return;
        }

        try {
            $c = $api->request('GET', 'organizations/'.$this->organization.'/erp/context', ['section' => 'journals'])->json();
            abort_unless(
                is_array($c)
                && ($c['organization_id'] ?? null) === $this->organization
                && ($c['section'] ?? null) === 'journals'
                && is_array($c['data'] ?? null),
                503,
            );
            foreach ($c['data'] as $row) {
                abort_unless(($row['organization_id'] ?? null) === $this->organization && is_string($row['id'] ?? null), 503);
            }
            $this->journalContext = $c;
        } catch (\Throwable) {
            $this->journalContext = null;
            $this->loadError = 'Akses pencatatan biaya & pembukuan memerlukan peran Owner/Admin Pusat atau Pimpinan Mitra.';
        }
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        foreach ($this->journalContext['forms'] ?? [] as $idx => $form) {
            $isExpense = ($form['operation'] ?? '') === 'expense';
            $actions[] = Action::make('fin_create_'.$idx)
                ->label($isExpense ? '+ Catat Biaya Operasional' : '+ '.$form['label'])
                ->icon($isExpense ? Heroicon::OutlinedBanknotes : Heroicon::OutlinedDocumentText)
                ->color($isExpense ? 'primary' : 'gray')
                ->modalHeading($form['label'])
                ->modalSubmitActionLabel('Simpan Pengajuan')
                ->schema(fn (): array => ErpFilamentForm::schema($form))
                ->disabled(fn (): bool => $this->getPendingState() !== null)
                ->action(function (array $data) use ($form): void {
                    if ($this->organization && ErpFilamentForm::submit($this->organization, $form, $data)) {
                        $this->loadContext();
                    }
                });
        }

        if ($this->organization) {
            $actions[] = Action::make('coa')
                ->label('Atur Akun & Periode')
                ->color('gray')
                ->url(AccountingBooksPage::getUrl(['organization' => $this->organization, 'section' => 'accounts']));
        }

        return $actions;
    }

    protected function rowFormsById(string $rowId): array
    {
        foreach ($this->journalContext['data'] ?? [] as $row) {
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
                $out = [];
                foreach ($this->journalContext['data'] ?? [] as $row) {
                    $info = ErpSummaryPresenter::present($row, 'journals');
                    $id = (string) $row['id'];
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'title' => $info['title'],
                        'details' => collect($info['pairs'])->map(fn ($p) => $p['label'].': '.$p['value'])->implode(' | '),
                        'status_label' => $info['status']['label'],
                        'status_tone' => $info['status']['tone'],
                        'forms_count' => count($row['forms'] ?? []),
                        'primary_label' => (string) ($row['forms'][0]['label'] ?? 'Tindakan'),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('title')
                    ->label('Nomor / Bukti')
                    ->weight('bold')
                    ->searchable(),
                TextColumn::make('details')
                    ->label('Rincian Debit / Kredit & Catatan')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => match ($record['status_tone']) {
                        'success' => 'success',
                        'warning' => 'warning',
                        'danger' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('decide')
                    ->label(fn (array $record): string => $record['primary_label'])
                    ->modalHeading(fn (array $record): string => $record['primary_label'].' · '.$record['title'])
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
            ])
            ->emptyStateHeading('Belum ada catatan biaya / jurnal')
            ->emptyStateDescription('Pastikan Akun Buku Besar (Kas/Bank & Beban) serta Periode Terbuka sudah dibuat, lalu klik "+ Catat Biaya Operasional".');
    }
}
