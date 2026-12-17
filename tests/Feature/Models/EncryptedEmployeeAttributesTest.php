<?php

use FluxErp\Livewire\DataTables\EmployeeList;
use FluxErp\Models\Employee;
use FluxErp\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

function encryptEmployeeAttributesMigration(): object
{
    return require __DIR__
        . '/../../../database/migrations/2026_11_28_000001_encrypt_sensitive_columns_on_employees_and_users_table.php';
}

function foreignCiphertext(string $value): string
{
    return (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString($value);
}

beforeEach(function (): void {
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'social_security_number' => '12 150590 M 123',
        'tax_identification_number' => '12345678901',
        'health_insurance_member_number' => 'A123456789',
        'iban' => 'de89 3704 0044 0532 0130 00',
    ]);
});

test('sensitive employee attributes are stored encrypted', function (): void {
    $row = DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->first();

    expect($row->social_security_number)->not->toContain('150590')
        ->and(Crypt::decryptString($row->social_security_number))->toBe('12 150590 M 123')
        ->and(Crypt::decryptString($row->tax_identification_number))->toBe('12345678901')
        ->and(Crypt::decryptString($row->health_insurance_member_number))->toBe('A123456789')
        ->and(Crypt::decryptString($row->iban))->toBe('DE89370400440532013000')
        ->and($this->employee->fresh()->iban)->toBe('DE89370400440532013000');
});

test('the user iban is stored encrypted', function (): void {
    $this->user->update(['iban' => 'de89 3704 0044 0532 0130 00']);

    $raw = DB::table('users')
        ->where('id', $this->user->getKey())
        ->value('iban');

    expect($raw)->not->toContain('DE89')
        ->and(Crypt::decryptString($raw))->toBe('DE89370400440532013000')
        ->and(
            User::query()
                ->whereKey($this->user->getKey())
                ->value('iban')
        )
        ->toBe('DE89370400440532013000');
});

test('encrypted attributes are left out of the search index', function (): void {
    $searchable = $this->employee->toSearchableArray();

    expect($searchable)->toHaveKey('lastname')
        ->not->toHaveKey('social_security_number')
        ->not->toHaveKey('tax_identification_number')
        ->not->toHaveKey('health_insurance_member_number')
        ->not->toHaveKey('iban');
});

test('the employee list does not offer encrypted columns', function (): void {
    $cols = Livewire::test(EmployeeList::class)
        ->instance()
        ->getAvailableCols();

    expect($cols)->toContain('lastname')
        ->not->toContain('social_security_number')
        ->not->toContain('tax_identification_number')
        ->not->toContain('health_insurance_member_number')
        ->not->toContain('iban');
});

test('the migration encrypts plain values once', function (): void {
    $migration = encryptEmployeeAttributesMigration();
    $encrypted = Crypt::encryptString('99999999999');

    DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->update([
            'social_security_number' => '12 150590 M 123',
            'tax_identification_number' => $encrypted,
            'iban' => null,
        ]);
    DB::table('users')
        ->where('id', $this->user->getKey())
        ->update(['iban' => 'DE89370400440532013000']);

    $migration->up();

    $row = DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->first();
    expect(Crypt::decryptString($row->social_security_number))->toBe('12 150590 M 123')
        ->and($row->tax_identification_number)->toBe($encrypted)
        ->and($row->iban)->toBeNull()
        ->and(
            Crypt::decryptString(
                DB::table('users')
                    ->where('id', $this->user->getKey())
                    ->value('iban')
            )
        )
        ->toBe('DE89370400440532013000');
});

test('saving without an iban keeps it null', function (): void {
    $this->employee->update(['iban' => null]);
    $this->user->update(['iban' => null]);

    expect(
        DB::table('employees')
            ->where('id', $this->employee->getKey())
            ->value('iban')
    )
        ->toBeNull()
        ->and(
            DB::table('users')
                ->where('id', $this->user->getKey())
                ->value('iban')
        )
        ->toBeNull();
});

test('the migration refuses ciphertext of another key', function (): void {
    $foreign = foreignCiphertext('12 150590 M 123');

    DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->update(['social_security_number' => $foreign]);

    expect(fn () => encryptEmployeeAttributesMigration()->up())
        ->toThrow(RuntimeException::class)
        ->and(
            DB::table('employees')
                ->where('id', $this->employee->getKey())
                ->value('social_security_number')
        )
        ->toBe($foreign);
});

test('the migration changes no value when it refuses ciphertext of another key', function (): void {
    $foreign = foreignCiphertext('DE89370400440532013000');

    DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->update(['tax_identification_number' => '12345678901']);
    DB::table('users')
        ->where('id', $this->user->getKey())
        ->update(['iban' => $foreign]);

    expect(fn () => encryptEmployeeAttributesMigration()->up())
        ->toThrow(RuntimeException::class)
        ->and(
            DB::table('employees')
                ->where('id', $this->employee->getKey())
                ->value('tax_identification_number')
        )
        ->toBe('12345678901')
        ->and(
            DB::table('users')
                ->where('id', $this->user->getKey())
                ->value('iban')
        )
        ->toBe($foreign);
});

test('the migration widens string columns to text', function (): void {
    Schema::table('employees', function (Illuminate\Database\Schema\Blueprint $table): void {
        $table->string('iban')
            ->nullable()
            ->change();
    });
    DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->update(['iban' => 'DE89370400440532013000']);

    encryptEmployeeAttributesMigration()->up();

    expect(Schema::getColumnType('employees', 'iban'))->toBe('text')
        ->and(
            Crypt::decryptString(
                DB::table('employees')
                    ->where('id', $this->employee->getKey())
                    ->value('iban')
            )
        )
        ->toBe('DE89370400440532013000');
});

test('the migration decrypts and narrows the columns on rollback', function (): void {
    encryptEmployeeAttributesMigration()->down();

    $row = DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->first();

    expect(Schema::getColumnType('employees', 'social_security_number'))->toBe('varchar')
        ->and($row->social_security_number)->toBe('12 150590 M 123')
        ->and($row->iban)->toBe('DE89370400440532013000');
});

test('the migration refuses a rollback it cannot decrypt', function (): void {
    $foreign = foreignCiphertext('12 150590 M 123');

    DB::table('employees')
        ->where('id', $this->employee->getKey())
        ->update(['social_security_number' => $foreign]);

    expect(fn () => encryptEmployeeAttributesMigration()->down())
        ->toThrow(RuntimeException::class)
        ->and(Schema::getColumnType('employees', 'social_security_number'))->toBe('text')
        ->and(
            DB::table('employees')
                ->where('id', $this->employee->getKey())
                ->value('social_security_number')
        )
        ->toBe($foreign);
});

test('the migration removes the plain values from the activity log', function (): void {
    $changes = [
        'attributes' => [
            'lastname' => 'Employee',
            'social_security_number' => '12 150590 M 123',
            'iban' => 'DE89',
        ],
        'old' => ['lastname' => 'Old', 'tax_identification_number' => '12345678901'],
    ];
    $employeeLog = DB::table('activity_log')->insertGetId([
        'log_name' => 'model_events',
        'description' => 'updated',
        'subject_type' => 'employee',
        'subject_id' => $this->employee->getKey(),
        'event' => 'updated',
        'attribute_changes' => json_encode($changes),
        'properties' => json_encode(array_merge($changes, ['note' => 'kept'])),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $userLog = DB::table('activity_log')->insertGetId([
        'log_name' => 'model_events',
        'description' => 'updated',
        'subject_type' => 'user',
        'subject_id' => $this->user->getKey(),
        'event' => 'updated',
        'attribute_changes' => json_encode([
            'attributes' => [
                'iban' => 'DE89',
                'firstname' => 'Max',
            ],
        ]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $otherLog = DB::table('activity_log')->insertGetId([
        'log_name' => 'model_events',
        'description' => 'updated',
        'subject_type' => 'contact_bank_connection',
        'subject_id' => 1,
        'event' => 'updated',
        'attribute_changes' => json_encode(['attributes' => ['iban' => 'DE89']]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    encryptEmployeeAttributesMigration()->up();

    $employeeRow = DB::table('activity_log')
        ->where('id', $employeeLog)
        ->first();
    $userRow = DB::table('activity_log')
        ->where('id', $userLog)
        ->first();

    expect(json_decode($employeeRow->attribute_changes, true))->toEqual([
        'attributes' => ['lastname' => 'Employee'],
        'old' => ['lastname' => 'Old'],
    ])
        ->and(json_decode($employeeRow->properties, true))->toEqual([
            'attributes' => ['lastname' => 'Employee'],
            'old' => ['lastname' => 'Old'],
            'note' => 'kept',
        ])
        ->and(json_decode($userRow->attribute_changes, true))
        ->toEqual(['attributes' => ['firstname' => 'Max']])
        ->and(
            json_decode(
                DB::table('activity_log')
                    ->where('id', $otherLog)
                    ->value('attribute_changes'),
                true
            )
        )
        ->toEqual(['attributes' => ['iban' => 'DE89']]);
});

test('the migration keeps empty objects in the activity log', function (): void {
    $log = DB::table('activity_log')->insertGetId([
        'log_name' => 'model_events',
        'description' => 'updated',
        'subject_type' => 'employee',
        'subject_id' => $this->employee->getKey(),
        'event' => 'updated',
        'attribute_changes' => json_encode([
            'attributes' => ['iban' => 'DE89'],
            'old' => new stdClass(),
        ]),
        'properties' => json_encode([
            'attributes' => ['iban' => 'DE89'],
            'old' => new stdClass(),
            'meta' => new stdClass(),
        ]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    encryptEmployeeAttributesMigration()->up();

    $row = DB::table('activity_log')
        ->where('id', $log)
        ->first();
    $properties = json_decode($row->properties);
    $changes = json_decode($row->attribute_changes);

    expect($properties->attributes)->toBeInstanceOf(stdClass::class)
        ->and((array) $properties->attributes)->toBe([])
        ->and($properties->old)->toBeInstanceOf(stdClass::class)
        ->and($properties->meta)->toBeInstanceOf(stdClass::class)
        ->and($changes->attributes)->toBeInstanceOf(stdClass::class)
        ->and($changes->old)->toBeInstanceOf(stdClass::class);
});
