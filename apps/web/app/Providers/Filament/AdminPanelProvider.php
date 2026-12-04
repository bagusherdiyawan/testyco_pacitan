<?php

namespace App\Providers\Filament;

use App\Modules\Identity\Presentation\ApiSession;
use Filament\Actions\Action;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('workspace')
            ->path('')
            ->authGuard('api_session')
            ->brandName('Testyco ERP')
            ->darkMode(false)
            ->colors([
                'primary' => '#b91c1c',
                'gray' => Color::Stone,
                'info' => Color::Sky,
                'success' => Color::Emerald,
                'warning' => Color::Amber,
                'danger' => Color::Rose,
            ])
            ->homeUrl('/dashboard')
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups([
                NavigationGroup::make('Operasional Toko & Kasir'),
                NavigationGroup::make('Dapur Pusat & ERP'),
                NavigationGroup::make('Keuangan & Laporan')->collapsed(),
                NavigationGroup::make('Organisasi & Pengaturan')->collapsed(),
            ])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString('<link rel="stylesheet" href="/filament-elegant-light.css?v='.@filemtime(public_path('filament-elegant-light.css')).'">'),
            )
            ->userMenuItems([
                'account' => Action::make('account')
                    ->label('Ganti Kata Sandi & Keamanan')
                    ->icon(Heroicon::OutlinedKey)
                    ->url('/account'),
                'logout' => Action::make('logout')
                    ->label('Keluar')
                    ->icon(Heroicon::ArrowLeftEndOnRectangle)
                    ->url('/logout')
                    ->postToUrl(),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                ApiSession::class,
            ], isPersistent: true);
    }
}
