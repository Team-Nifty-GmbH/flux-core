<?php

use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

test('encrypted_attributes lists every encrypted cast', function (): void {
    $model = new class() extends Model
    {
        protected function casts(): array
        {
            return [
                'name' => 'string',
                'password' => 'hashed',
                'iban' => 'encrypted',
                'payload' => 'encrypted:array',
                'settings' => AsEncryptedArrayObject::class,
                'tokens' => AsEncryptedCollection::class . ':' . Collection::class,
            ];
        }
    };

    expect(encrypted_attributes($model))->toBe(['iban', 'payload', 'settings', 'tokens']);
});
