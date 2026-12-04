<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use App\Shared\Application\WibPeriod;
use BackedEnum;
use Carbon\CarbonImmutable;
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

class AuditTrailPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'audit';

    protected static ?string $navigationLabel = 'Jejak Audit';

    protected static ?string $title = 'Jejak Audit & Aktivitas Sistem';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.audit-trail';

    #[Url]
    public ?string $organization = null;

    #[Url]
    public ?string $from_day = null;

    #[Url]
    public ?string $to_day = null;

    #[Url]
    public string $action_filter = '';

    #[Url]
    public string $subject_id = '';

    /** @var array<int, array<string, mixed>> */
    public array $organizations = [];

    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public string $visibility = '';

    public ?string $loadError = null;

    public function mount(): void
    {
        $cal = WibPeriod::fromDays($this->from_day, $this->to_day)->calendar();
        $this->from_day = $cal['from_day'];
        $this->to_day = $cal['to_day'];
        $this->loadAudit();
    }

    public function selectOrganization(string $orgId): void
    {
        $this->organization = $orgId;
        $this->resetPage();
        $this->loadAudit();
    }

    public function applyFilters(): void
    {
        $this->resetPage();
        $this->loadAudit();
    }

    protected function loadAudit(): void
    {
        $this->loadError = null;
        $api = app(Backend::class);
        try {
            $this->organizations = $api->all('organizations');
        } catch (\Throwable) {
            $this->organizations = [];
            $this->entries = [];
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
            $period = WibPeriod::fromDays($this->from_day, $this->to_day);
            $query = array_filter([
                ...$period->api(),
                'action' => trim($this->action_filter) ?: null,
                'subject_id' => trim($this->subject_id) ?: null,
                'page' => 1,
            ]);
            $payload = $api->request('GET', "organizations/{$this->organization}/audit", $query)->json();
            abort_unless(
                is_array($payload)
                && data_get($payload, 'organization.id') === $this->organization
                && in_array($payload['visibility'] ?? null, ['organization', 'onboarding'], true)
                && is_array($payload['data'] ?? null),
                503,
            );
            foreach ($payload['data'] as $entry) {
                abort_unless(is_array($entry) && ($entry['organization_id'] ?? null) === $this->organization, 503);
            }
            $this->visibility = (string) $payload['visibility'];
            $this->entries = $payload['data'];
        } catch (\Throwable) {
            $this->entries = [];
            $this->loadError = 'Jejak audit memerlukan izin pengelola organisasi dan rentang maksimal 31 hari.';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label('Unduh CSV Audit')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => $this->organization !== null && $this->loadError === null)
                ->url(fn (): string => $this->organization
                    ? "/app/organizations/{$this->organization}/audit/export?".http_build_query(array_filter([
                        'from_day' => $this->from_day,
                        'to_day' => $this->to_day,
                        'action' => trim($this->action_filter) ?: null,
                        'subject_id' => trim($this->subject_id) ?: null,
                    ]))
                    : '#'),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->entries as $e) {
                    $id = (string) ($e['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'time' => isset($e['created_at'])
                            ? CarbonImmutable::parse($e['created_at'])->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
                            : '-',
                        'action' => (string) ($e['action'] ?? '-'),
                        'actor' => (string) ($e['actor_name'] ?? 'Sistem'),
                        'subject' => trim(((string) ($e['subject_type'] ?? '')).' '.((string) ($e['subject_id'] ?? ''))),
                        'detail' => is_array($e['metadata'] ?? null) && $e['metadata'] !== []
                            ? json_encode($e['metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                            : '—',
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('time')->label('Waktu (WIB)'),
                TextColumn::make('action')->label('Aksi')->badge()->color('info')->searchable(),
                TextColumn::make('actor')->label('Pelaku')->weight('bold')->searchable(),
                TextColumn::make('subject')->label('Subjek')->wrap()->searchable(),
                TextColumn::make('detail')->label('Ringkasan Metadata')->wrap()->limit(120),
            ])
            ->emptyStateHeading('Tidak ada catatan audit pada periode ini');
    }
}
