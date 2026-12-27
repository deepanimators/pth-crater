<?php

namespace Crater\Providers;

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Paginator::useBootstrapThree();
        $this->loadJsonTranslationsFrom(resource_path('scripts/locales'));

        if (\Storage::disk('local')->has('database_created') && Schema::hasTable('abilities')) {
            $this->addMenus();
        }
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Rate limiter counters (throttle:180,1 and SecurityThrottle) must live in a shared store (audit F5).
        $this->app->singleton(\Illuminate\Cache\RateLimiter::class, function ($app) {
            return new \Illuminate\Cache\RateLimiter(\Crater\Support\ThrottleStore::cache());
        });

        // Mobile push: the Expo sender only when PUSH_ENABLED=true (resolved per call, so config can change at runtime).
        $this->app->bind(\Crater\Services\Push\PushNotifier::class, function () {
            return config('mobile.push.enabled')
                ? new \Crater\Services\Push\ExpoPushNotifier()
                : new \Crater\Services\Push\NullPushNotifier();
        });
    }

    public function addMenus()
    {
        //main menu
        \Menu::make('main_menu', function ($menu) {
            foreach (config('crater.main_menu') as $data) {
                $this->generateMenu($menu, $data);
            }
        });

        //setting menu
        \Menu::make('setting_menu', function ($menu) {
            foreach (config('crater.setting_menu') as $data) {
                $this->generateMenu($menu, $data);
            }
        });

        \Menu::make('customer_portal_menu', function ($menu) {
            foreach (config('crater.customer_menu') as $data) {
                $this->generateMenu($menu, $data);
            }
        });
    }

    public function generateMenu($menu, $data)
    {
        $menu->add($data['title'], $data['link'])
            ->data('icon', $data['icon'])
            ->data('name', $data['name'])
            ->data('owner_only', $data['owner_only'])
            ->data('ability', $data['ability'])
            ->data('model', $data['model'])
            ->data('group', $data['group'])
            ->data('group_title', $data['group_title'] ?? '');
    }
}
