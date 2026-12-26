<?php

namespace FluxErp\Database\Factories;

use FluxErp\Models\DocumentTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

class DocumentTemplateFactory extends Factory
{
    protected $model = DocumentTemplate::class;

    public function definition(): array
    {
        return [
            'name' => fake()->sentence(3),
            'html_body' => '<p>' . fake()->paragraph() . '</p>',
            'is_signable' => fake()->boolean(),
            'is_active' => true,
        ];
    }
}
