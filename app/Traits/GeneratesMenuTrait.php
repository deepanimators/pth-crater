<?php

namespace Crater\Traits;

use Crater\Support\Modules\ModuleGate;
use Illuminate\Support\Facades\Gate;

trait GeneratesMenuTrait
{
    public function generateMenu($key, $user)
    {
        $menu = [];

        foreach (\Menu::get($key)->items->toArray() as $data) {
            // Menu entries tagged with data('module', '<slug>') only show while that module is usable.
            $module = $data->data['module'] ?? null;

            if ($module && ! ModuleGate::allows($module)) {
                continue;
            }

            if ($user->checkAccess($data)) {
                $menu[] = [
                    'title' => $data->title,
                    'link' => $data->link->path['url'],
                    'icon' => $data->data['icon'],
                    'name' => $data->data['name'],
                    'group' => $data->data['group'],
                ];
            }
        }

        if ($key === 'main_menu' && config('marketplace.inject_menu')) {
            $menu = array_merge($menu, $this->moduleMenuItems($user));
        }

        return $menu;
    }

    /** Sidebar entries declared in module.json of the modules this company may use (off by default until the pages exist). */
    protected function moduleMenuItems($user): array
    {
        $items = [];

        try {
            $registry = app(\Crater\Support\Modules\ModuleRegistry::class);

            foreach ($registry->all() as $slug => $manifest) {
                if (! ModuleGate::allows($slug)) {
                    continue;
                }

                foreach ($registry->menu($slug) as $entry) {
                    if ($entry['ability'] && ! $user->isOwner() && ! Gate::forUser($user)->allows($entry['ability'])) {
                        continue;
                    }

                    $items[] = [
                        'order' => $entry['order'],
                        'title' => $entry['title'],
                        'link' => $entry['route'],
                        'icon' => $entry['icon'],
                        'name' => $entry['name'],
                        'group' => $entry['group'],
                    ];
                }
            }

            usort($items, function ($a, $b) {
                return [$a['group'], $a['order']] <=> [$b['group'], $b['order']];
            });

            foreach ($items as &$item) {
                unset($item['order']);
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $items;
    }
}
