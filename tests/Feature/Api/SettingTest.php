<?php

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Models\Permission;
use FluxErp\Settings\CoreSettings;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    CoreSettings::fake([
        'install_done' => false,
        'customer_comment_models' => [],
        'dashboard_time_frame' => TimeFrameEnum::ThisMonth,
        'license_key' => null,
        'formal_salutation' => false,
        'move_media_to_private_disk' => true,
        'notification_popups' => true,
        'show_work_time_corrections' => false,
    ]);

    $this->permissions = [
        'update' => Permission::findOrCreate('api.settings.put', 'sanctum'),
    ];
});

test('update setting', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->put('/api/settings', [
        'settings_class' => CoreSettings::class,
        'install_done' => true,
        'formal_salutation' => true,
    ]);

    $response->assertOk();

    $updatedSettings = app(CoreSettings::class);
    expect($updatedSettings->install_done)->toBe(true)
        ->and($updatedSettings->formal_salutation)->toBe(true);
});

test('moving media can be switched off', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $this->actingAs($this->user)
        ->put('/api/settings', [
            'settings_class' => CoreSettings::class,
            'move_media_to_private_disk' => false,
        ])
        ->assertOk();

    expect(app(CoreSettings::class)->move_media_to_private_disk)->toBeFalse();
});

test('moving media stays on when all values are sent back', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $this->actingAs($this->user)
        ->put('/api/settings', array_merge(
            app(CoreSettings::class)->toArray(),
            ['settings_class' => CoreSettings::class, 'formal_salutation' => true]
        ))
        ->assertOk();

    expect(app(CoreSettings::class))
        ->formal_salutation->toBeTrue()
        ->move_media_to_private_disk->toBeTrue();
});

test('moving media cannot be switched on', function (mixed $value): void {
    $settings = app(CoreSettings::class);
    $settings->move_media_to_private_disk = false;
    $settings->save();
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $this->actingAs($this->user)
        ->put('/api/settings', [
            'settings_class' => CoreSettings::class,
            'move_media_to_private_disk' => $value,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['move_media_to_private_disk']);

    expect(app(CoreSettings::class)->move_media_to_private_disk)->toBeFalse();
})->with([true, 1, '1', 'true', 'false', 'no', 'off']);

test('update setting validation error', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->put('/api/settings', [
        'settings_class' => CoreSettings::class,
        'install_done' => 'invalid-boolean-value',
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['install_done']);
});

test('update setting without permission', function (): void {
    $this->user->revokePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->put('/api/settings', [
        'settings_class' => CoreSettings::class,
        'install_done' => true,
    ]);

    $response->assertForbidden();
});

test('update setting missing settings_class', function (): void {
    $this->user->givePermissionTo($this->permissions['update']);
    Sanctum::actingAs($this->user, ['user']);

    $response = $this->actingAs($this->user)->put('/api/settings', [
        'install_done' => true,
    ]);

    $response->assertUnprocessable();
    $response->assertJsonValidationErrors(['settings_class']);
});
