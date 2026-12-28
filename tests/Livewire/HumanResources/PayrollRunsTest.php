<?php

use FluxErp\Livewire\HumanResources\PayrollRuns;
use FluxErp\Models\PayrollRun;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(PayrollRuns::class)
        ->assertOk();
});

test('creates a payroll run for the chosen month and opens it', function (): void {
    $component = Livewire::test(PayrollRuns::class)
        ->call('edit')
        ->set('payrollRunForm.tenant_id', $this->dbTenant->getKey())
        ->set('payrollRunForm.period', '2026-03-15')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $payrollRun = PayrollRun::query()
        ->where('tenant_id', $this->dbTenant->getKey())
        ->sole();

    expect($payrollRun->period->toDateString())->toBe('2026-03-01');

    $component->assertRedirect(
        route('human-resources.payroll-runs.show', ['id' => $payrollRun->getKey()])
    );
});
