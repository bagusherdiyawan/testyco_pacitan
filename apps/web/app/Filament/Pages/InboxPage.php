<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\ArrayRecord;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class InboxPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'inbox';

    protected static ?string $navigationLabel = 'Kotak Masuk';

    protected static ?string $title = 'Kotak Masuk & Pengingat Sistem';

    protected static string | UnitEnum | null $navigationGroup = 'Organisasi & Pengaturan';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedInbox;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.inbox';

    /** @var array<int, array<string, mixed>> */
    public array $entries = [];

    public bool $emailEnabled = false;

    public int $prefVersion = 0;

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadInbox();
    }

    protected function loadInbox(): void
    {
        $this->loadError = null;
        try {
            $c = app(Backend::class)->request('GET', 'inbox', ['page' => 1])->json();
            abort_unless(($c['user_id'] ?? null) === session('api_user.id') && is_array($c['data'] ?? null), 503);
            $this->entries = $c['data'];
            $this->emailEnabled = (bool) data_get($c, 'preferences.email_enabled', false);
            $this->prefVersion = (int) data_get($c, 'preferences.version', 0);
        } catch (\Throwable) {
            $this->entries = [];
            $this->loadError = 'Gagal memuat kotak masuk dari API.';
        }
    }

    public function toggleEmailNotifications(): void
    {
        try {
            $next = ! $this->emailEnabled;
            $d = app(Backend::class)->request('POST', 'inbox/preferences', [
                'version' => $this->prefVersion,
                'email_enabled' => $next,
            ])->json('data');
            abort_unless(($d['version'] ?? null) === $this->prefVersion + 1, 503);
            $this->emailEnabled = (bool) $d['email_enabled'];
            $this->prefVersion = (int) $d['version'];
            Notification::make()
                ->title($this->emailEnabled ? 'Notifikasi email diaktifkan.' : 'Notifikasi email dimatikan.')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage() ?: 'Gagal mengubah preferensi email.')->danger()->send();
        }
    }

    protected function mapFilamentTarget(string $localPath): string
    {
        if (preg_match('~^/app/orders/([A-Za-z0-9_-]+)~', $localPath, $m)) {
            return OrderDetailPage::getUrl(['order' => $m[1]]);
        }
        if (preg_match('~^/app/stores/([A-Za-z0-9_-]+)/operations~', $localPath, $m)) {
            return StoreOperationsPage::getUrl(['store' => $m[1]]);
        }
        if (preg_match('~^/app/organizations/([A-Za-z0-9_-]+)/food-safety~', $localPath, $m)) {
            return GovernanceHubPage::getUrl(['organization' => $m[1], 'tab' => 'food_safety']);
        }
        if (preg_match('~^/app/organizations/([A-Za-z0-9_-]+)/recalls~', $localPath, $m)) {
            return GovernanceHubPage::getUrl(['organization' => $m[1], 'tab' => 'recalls']);
        }
        if (preg_match('~^/app/organizations/([A-Za-z0-9_-]+)/commercial-agreements~', $localPath, $m)) {
            return GovernanceHubPage::getUrl(['organization' => $m[1], 'tab' => 'commercial']);
        }
        if (preg_match('~^/app/partner-openings~', $localPath)) {
            return PartnerOpeningsPage::getUrl();
        }
        if (preg_match('~^/app/assets/~', $localPath)) {
            return GovernanceHubPage::getUrl(['tab' => 'assets']);
        }

        return WorkspaceOverview::getUrl();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $out = [];
                foreach ($this->entries as $row) {
                    $id = (string) ($row['id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $read = ! empty($row['read_at']);
                    $out[$id] = [
                        ArrayRecord::getKeyName() => $id,
                        'id' => $id,
                        'title' => (string) ($row['title'] ?? '-'),
                        'body' => (string) ($row['body'] ?? ''),
                        'time' => isset($row['created_at'])
                            ? CarbonImmutable::parse($row['created_at'])->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
                            : '-',
                        'read' => $read,
                        'status_label' => $read ? 'Dibaca' : 'Baru',
                        'target_url' => $this->mapFilamentTarget((string) ($row['local_path'] ?? '')),
                    ];
                }

                return $out;
            })
            ->columns([
                TextColumn::make('time')->label('Waktu (WIB)'),
                TextColumn::make('title')
                    ->label('Pesan & Pengingat')
                    ->description(fn (array $record): string => $record['body'])
                    ->weight('bold')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->color(fn (array $record): string => $record['read'] ? 'gray' : 'primary'),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Buka Halaman')
                    ->color('gray')
                    ->url(fn (array $record): string => $record['target_url']),
                Action::make('mark_read')
                    ->label('Tandai Dibaca')
                    ->color('success')
                    ->visible(fn (array $record): bool => ! $record['read'])
                    ->action(function (array $record): void {
                        try {
                            app(Backend::class)->request('POST', "inbox/{$record['id']}/read");
                            Notification::make()->title('Notifikasi ditandai sudah dibaca.')->success()->send();
                            $this->loadInbox();
                        } catch (\Throwable $e) {
                            Notification::make()->title($e->getMessage() ?: 'Gagal menandai notifikasi.')->danger()->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Kotak masuk bersih')
            ->emptyStateDescription('Pengingat stok minimum, kontrak, recall, dan persetujuan akan tampil di sini.');
    }
}
