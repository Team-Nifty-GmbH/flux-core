<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Facades\Menu;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Settings extends Component
{
    public array $setting = [];

    #[Locked]
    #[Url(as: 'setting-entry')]
    public ?string $settingComponent = null;

    #[Locked]
    public array $settings = [];

    public function mount(): void
    {
        $this->settings = $this->prepareSettings(data_get(Menu::forGuard('web'), 'settings.children', []));

        if ($this->settingComponent) {
            $this->setting = $this->findSettingByComponent($this->settings, $this->settingComponent)
                ?? throw new NotFoundHttpException('Settings not found.');
        }
    }

    public function render(): View
    {
        return view('flux::livewire.settings.settings');
    }

    public function showSetting(array $setting): void
    {
        $component = data_get($setting, 'component');
        $allowedSetting = is_string($component) ? $this->findSettingByComponent($this->settings, $component) : null;

        if (is_null($allowedSetting)) {
            $this->skipRender();

            return;
        }

        $this->settingComponent = $component;
        $this->setting = $allowedSetting;
    }

    protected function findSettingByComponent(array $settings, string $component): ?array
    {
        foreach ($settings as $setting) {
            if (data_get($setting, 'component') === $component) {
                return $setting;
            }

            if ($children = data_get($setting, 'children')) {
                $found = $this->findSettingByComponent($children, $component);

                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function prepareSettings(array $settings, array $parent = []): array
    {
        foreach ($settings as $key => &$setting) {
            $label = __(Str::headline(data_get($setting, 'label', '')));
            data_set($settings, $key . '.label', $label);
            data_set($settings, $key . '.id', data_get($setting, 'uri', Str::uuid()->toString()));

            if ($parent) {
                data_set($settings, $key . '.path', data_get($parent, 'path') . ' -> ' . $label);
            } else {
                data_set($settings, $key . '.path', $label);
            }

            if ($children = data_get($setting, 'children')) {
                $setting['children'] = $this->prepareSettings($children, $setting);

                if (count($setting['children']) === 0) {
                    unset($settings[$key]);

                    continue;
                }
            }

            if (! data_get($setting, 'uri')) {
                // the menu already drops the entries the user may not open, which can leave a group empty
                if (! data_get($setting, 'children')) {
                    unset($settings[$key]);
                }

                continue;
            }

            $route = Route::getRoutes()
                ->match(Request::create(
                    Str::of(request()->schemeAndHttpHost())->append(parse_url(data_get($setting, 'uri'), PHP_URL_PATH))
                ));
            data_set($settings, $key . '.component', app('livewire.finder')->normalizeName($route->getAction('controller')));

            $permission = route_to_permission($route);
            if (
                auth()->user()
                && (
                    ! in_array(HasRoles::class, class_uses_recursive(auth()->user()))
                    || ! auth()->user()->hasRole('Super Admin')
                )
            ) {
                try {
                    $hasPermission = auth()->user()?->hasPermissionTo($permission);
                } catch (PermissionDoesNotExist) {
                    $hasPermission = true;
                }

                if ($permission && ! $hasPermission) {
                    unset($settings[$key]);

                    continue;
                }
            }
        }

        return array_values(Arr::sort($settings, 'label'));
    }
}
