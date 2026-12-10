<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\CustomChatifyPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\RekapanPenggunaan;
use App\Filament\Widgets\CalendarWidget;
use App\Filament\Widgets\DashboardShortcuts;
use App\Filament\Widgets\LoanOperationsStats;
use App\Filament\Widgets\LoanStatusChart;
use App\Filament\Widgets\LoanUsageTrendChart;
use App\Filament\Widgets\MenuGridWidget;
use App\Filament\Widgets\OperationalPriorityWidget;
use App\Filament\Widgets\QuickActionsWidget;
use App\Filament\Widgets\RecentLoanRequests;
use App\Filament\Widgets\TechnicianTaskStats;
use App\Filament\Widgets\TicketAttentionWidget;
use App\Http\Middleware\EnsureAccountEnabled;
use App\Http\Middleware\VerifyCsrfToken;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Monzer\FilamentChatifyIntegration\ChatifyPlugin;
use Saade\FilamentFullCalendar\FilamentFullCalendarPlugin;
use SolutionForest\FilamentSimpleLightBox\SimpleLightBoxPlugin;
use Swis\Filament\Backgrounds\FilamentBackgroundsPlugin;
use Swis\Filament\Backgrounds\ImageProviders\Triangles;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->darkMode(false)
            ->brandLogo(fn () => view('filament.components.logo'))
            ->brandLogoHeight('2.5rem')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->favicon(asset('images/app/fav.png'))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('pwa.meta'))
            // Filament Shield owns the role form. Add guidance through a panel hook,
            // without overriding the vendor resource or changing its permissions.
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => request()->is('admin/shield/roles*')
                ? view('filament.components.shield-role-guidance') : '')
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => auth()->check()
                ? view('pwa.onboarding') : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('components.file-preview-modal'))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('pwa.client'))
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.components.session-recovery'))
            ->login(Login::class)
            ->profile(EditProfile::class, isSimple: false)
            ->databaseNotifications()
            ->databaseNotificationsPolling('60s')
            ->globalSearchKeyBindings(['ctrl+k', 'command+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->globalSearchDebounce('400ms')
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups([
                NavigationGroup::make()->label('Peminjaman'),
                NavigationGroup::make()->label('Laporan & Perbaikan'),
                NavigationGroup::make()->label('Laporan'),
                NavigationGroup::make()->label('Data Aset')->collapsed(),
                NavigationGroup::make()->label('Pengaturan')->collapsed(),
            ])
            ->unsavedChangesAlerts()
            ->maxContentWidth(MaxWidth::Full)
            ->userMenuItems([
                MenuItem::make()
                    ->label('Rekapan Penggunaan')
                    ->visible(fn (): bool => RekapanPenggunaan::canAccess())
                    ->icon('heroicon-o-chart-bar-square')
                    ->url(fn (): string => RekapanPenggunaan::getUrl())
                    ->sort(10),
            ])
            ->colors([
                'danger' => Color::Rose,
                'gray' => Color::Gray,
                'info' => Color::Blue,
                'primary' => Color::Indigo,
                'success' => Color::Emerald,
                'warning' => Color::Orange,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            // These role-specific widgets are mounted by Dashboard/TugasTeknisi,
            // not by the panel's default widget list. Register their aliases on
            // every request so Livewire can resolve later polling snapshots.
            ->livewireComponents([
                DashboardShortcuts::class,
                TicketAttentionWidget::class,
                TechnicianTaskStats::class,
                \App\Filament\Widgets\MaintenanceReportStats::class,
                \App\Filament\Widgets\MaintenanceReportUnits::class,
                \App\Filament\Widgets\MaintenanceOverdueTickets::class,
            ])
            ->widgets([
                // Widgets\AccountWidget::class,
                MenuGridWidget::class,
                LoanOperationsStats::class,
                OperationalPriorityWidget::class,
                QuickActionsWidget::class,
                LoanStatusChart::class,
                LoanUsageTrendChart::class,
                RecentLoanRequests::class,
                CalendarWidget::class,
                // Widgets\FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EnsureAccountEnabled::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                ChatifyPlugin::make()->customPage(CustomChatifyPage::class)
                    ->disableFloatingChatWidget(fn (): bool => ! CustomChatifyPage::canAccess()),
                SimpleLightBoxPlugin::make(),
                FilamentShieldPlugin::make(),
                FilamentBackgroundsPlugin::make()
                    ->imageProvider(
                        Triangles::make()
                    )
                    ->showAttribution(false),
                FilamentFullCalendarPlugin::make()
                    ->editable(false),
            ]);
    }
}
