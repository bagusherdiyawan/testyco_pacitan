<?php

namespace App\Filament\Pages;

use App\Modules\Identity\Infrastructure\Backend;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

class OrderDetailPage extends Page
{
    protected static ?string $slug = 'order-detail';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Detail Pesanan & Pengiriman';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedTruck;

    protected string $view = 'filament.pages.order-detail';

    #[Url]
    public ?string $order = null;

    /** @var array<string, mixed>|null */
    public ?array $record = null;

    /** @var array<int, array<string, mixed>> */
    public array $shipments = [];

    /** @var array<int, array<string, mixed>> */
    public array $stores = [];

    public ?string $loadError = null;

    public function mount(): void
    {
        $this->loadOrder();
    }

    protected function loadOrder(): void
    {
        $this->loadError = null;
        if (! $this->order) {
            $this->loadError = 'Pilih pesanan terlebih dahulu dari menu Pesanan Pusat & Kiriman.';

            return;
        }
        try {
            $api = app(Backend::class);
            $this->record = $api->request('GET', "orders/{$this->order}")->json('data');
            $this->shipments = $api->request('GET', "orders/{$this->order}/shipments")->json('data') ?? [];
            $this->stores = ($this->record['can_process'] ?? false) ? $api->all('stores') : [];
        } catch (\Throwable) {
            $this->record = null;
            $this->shipments = [];
            $this->loadError = 'Gagal memuat detail pesanan ini atau Anda tidak memiliki akses.';
        }
    }

    protected function getHeaderActions(): array
    {
        $rec = $this->record;
        $ra = $rec['recipient_actions'] ?? [];
        $actions = [
            Action::make('back')
                ->label('← Daftar Pesanan')
                ->color('gray')
                ->url(SupplyOrdersBoard::getUrl()),
        ];

        if (! $rec) {
            return $actions;
        }

        if ($ra['approve'] ?? false) {
            $actions[] = Action::make('approve')
                ->label('Setujui Pesanan')
                ->color('success')
                ->requiresConfirmation()
                ->action(function (): void {
                    $this->runOrderTransition('approve');
                });
        }

        if ($ra['reject'] ?? false) {
            $actions[] = Action::make('reject')
                ->label('Tolak Pesanan')
                ->color('danger')
                ->schema([TextInput::make('reason')->label('Alasan Penolakan')->required()])
                ->action(function (array $data): void {
                    $this->runOrderTransition('reject', ['reason' => $data['reason']]);
                });
        }

        if ($rec['can_process'] ?? false) {
            $storeOpts = array_column($this->stores, 'name', 'id');
            $actions[] = Action::make('process')
                ->label('Proses Gudang Pusat')
                ->schema([
                    Select::make('source_store_id')->label('Gudang Sumber Pengiriman')->options($storeOpts)->searchable()->required(),
                ])
                ->action(function (array $data): void {
                    $this->runOrderTransition('process', ['source_store_id' => $data['source_store_id']]);
                });
        }

        return $actions;
    }

    private function runOrderTransition(string $action, array $extra = []): void
    {
        if (! $this->order || ! $this->record) {
            return;
        }
        try {
            app(Backend::class)->request('POST', "orders/{$this->order}/{$action}", [
                'operation_id' => (string) Str::uuid(),
                'version' => (int) ($this->record['version'] ?? 1),
                ...$extra,
            ]);
            Notification::make()->title('Status pesanan berhasil diperbarui')->success()->send();
            $this->loadOrder();
        } catch (\Throwable $e) {
            Notification::make()->title('Gagal memperbarui pesanan')->body($e->getMessage())->danger()->send();
        }
    }
}
