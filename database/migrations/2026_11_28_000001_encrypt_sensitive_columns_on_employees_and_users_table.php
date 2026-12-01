<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        $this->ensureDecryptable();

        foreach ($this->columns() as $table => $columns) {
            $widen = array_filter(
                $columns,
                fn (string $column): bool => Schema::getColumnType($table, $column) !== 'text'
            );

            if ($widen) {
                Schema::table($table, function (Blueprint $table) use ($widen): void {
                    foreach ($widen as $column) {
                        $table->text($column)->nullable()->change();
                    }
                });
            }

            $this->transform(
                $table,
                $columns,
                fn (string $value): string => $this->isCiphertext($value) ? $value : Crypt::encryptString($value)
            );
        }

        $this->removeFromActivityLog();
    }

    public function down(): void
    {
        $this->ensureDecryptable();

        foreach ($this->columns() as $table => $columns) {
            $this->transform(
                $table,
                $columns,
                fn (string $value): string => $this->isCiphertext($value) ? $this->decrypt($value) : $value
            );

            Schema::table($table, function (Blueprint $table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->string($column)->nullable()->change();
                }
            });
        }
    }

    protected function columns(): array
    {
        return array_filter([
            'employees' => [
                'social_security_number',
                'tax_identification_number',
                'health_insurance_member_number',
                'iban',
            ],
            'users' => Schema::hasColumn('users', 'iban') ? ['iban'] : [],
        ]);
    }

    protected function decrypt(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $e) {
            throw new RuntimeException(
                'A value is encrypted with another key than the current APP_KEY. '
                . 'Set the previous key in APP_PREVIOUS_KEYS and run the migration again.',
                previous: $e
            );
        }
    }

    protected function ensureDecryptable(): void
    {
        foreach ($this->columns() as $table => $columns) {
            $this->transform(
                $table,
                $columns,
                function (string $value): string {
                    if ($this->isCiphertext($value)) {
                        $this->decrypt($value);
                    }

                    return $value;
                }
            );
        }
    }

    protected function isCiphertext(string $value): bool
    {
        $payload = json_decode(base64_decode($value, true) ?: '', true);

        return is_array($payload)
            && is_string(data_get($payload, 'iv'))
            && is_string(data_get($payload, 'value'))
            && is_string(data_get($payload, 'mac'));
    }

    protected function morphAliases(): array
    {
        return [
            'employees' => 'employee',
            'users' => 'user',
        ];
    }

    protected function removeFromActivityLog(): void
    {
        $tableName = config('activitylog.table_name', 'activity_log');
        $jsonColumns = array_filter(
            ['properties', 'attribute_changes'],
            fn (string $column): bool => Schema::hasColumn($tableName, $column)
        );

        foreach ($this->columns() as $table => $columns) {
            DB::table($tableName)
                ->where('subject_type', data_get($this->morphAliases(), $table))
                ->select(array_merge(['id'], $jsonColumns))
                ->chunkById(500, function (Collection $rows) use ($tableName, $jsonColumns, $columns): void {
                    foreach ($rows as $row) {
                        $values = [];

                        foreach ($jsonColumns as $jsonColumn) {
                            $changes = json_decode($row->{$jsonColumn} ?? '', true);

                            if (! is_array($changes)) {
                                continue;
                            }

                            $cleaned = $changes;

                            foreach (['attributes', 'old'] as $key) {
                                if (is_array(data_get($cleaned, $key))) {
                                    $cleaned[$key] = Arr::except($cleaned[$key], $columns);
                                }
                            }

                            if ($cleaned !== $changes) {
                                $values[$jsonColumn] = json_encode($cleaned);
                            }
                        }

                        if ($values) {
                            DB::table($tableName)->where('id', $row->id)->update($values);
                        }
                    }
                });
        }
    }

    protected function transform(string $table, array $columns, Closure $callback): void
    {
        DB::table($table)
            ->select(array_merge(['id'], $columns))
            ->chunkById(500, function (Collection $rows) use ($table, $columns, $callback): void {
                foreach ($rows as $row) {
                    $values = [];

                    foreach ($columns as $column) {
                        if (is_null($row->{$column})) {
                            continue;
                        }

                        $value = $callback($row->{$column});

                        if ($value !== $row->{$column}) {
                            $values[$column] = $value;
                        }
                    }

                    if ($values) {
                        DB::table($table)->where('id', $row->id)->update($values);
                    }
                }
            });
    }
};
