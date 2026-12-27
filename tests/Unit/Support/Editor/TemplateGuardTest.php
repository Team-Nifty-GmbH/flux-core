<?php

use FluxErp\Support\Editor\TemplateGuard;

test('a template may use what is written for records', function (string $template): void {
    TemplateGuard::assertSafe($template);

    expect(true)->toBeTrue();
})->with([
    'property path' => '{{ $order->addressInvoice?->firstname }}',
    'date format' => '{{ $order->invoice_date?->format(\'d.m.Y\') }}',
    'helper' => '{{ number_format((float) $order->total_gross_price, 2, \',\', \'.\') }}',
    'model default' => '{{ \FluxErp\Models\Currency::default()?->iso }}',
    'support class' => '{{ Number::currency(bcround($order->balance, 2)) }}',
    'relation query' => '{{ $order->paymentReminders()->latest()->whereNot(\'id\', 1)->first()?->created_at }}',
    'arrow function' => '{{ $orders->map(fn ($order) => $order->order_number)->join(\', \') }}',
    'condition and loop' => '@if($order->invoice_number) A @else B @endif @foreach ($orders as $item) {{ $item->id }} @endforeach',
    'current user' => '{{ auth()->user()?->name }}',
    'raw echo with array' => '{!! [\'A\' => \'x\'][$order->tenant?->tenant_code] ?? e($order->tenant?->name) !!}',
    'enum' => '{{ \FluxErp\Enums\SalutationEnum::tryFrom($order->salutation ?? \'mr\')?->value }}',
    'switch' => '@switch($order->type) @case(1) A @break @default B @endswitch',
    'empty loop' => '@forelse ($orders as $order) {{ $loop->iteration }} @empty none @endforelse',
    'property of every item' => '{{ $orders->map->order_number->implode(\', \') }}',
    'retriever with a field' => '{{ $orders->sum(\'total\') }} {{ $orders->sortBy(\'id\')->first()?->id }}',
    'media query' => '<style>@media print { p { color: red } }</style>',
    'currency sign between variables' => '{{ $order->total }}${{ $order->currency }}',
    'backtick between variables' => '{{ $order->total }}`{{ $order->currency }}',
    'long text' => str_repeat('<p>Text</p>', 500),
    'mail address with php' => '<p>info@php-agentur.example</p>',
    'mail address' => '<p>Write to info@example.com</p>',
]);

test('a template is refused when it reaches past the record', function (string $template): void {
    expect(fn () => TemplateGuard::assertSafe($template))->toThrow(InvalidArgumentException::class);
})->with([
    'php directive' => '@php $a = 1; @endphp',
    'php tag' => '<?php echo 1; ?>',
    'short echo tag' => '<?= 1 ?>',
    'unknown function' => '{{ php_uname() }}',
    'qualified function' => '{{ \file_get_contents("notes.txt") }}',
    'config' => '{{ config("app.name") }}',
    'container' => '{{ app("files")->get("notes.txt") }}',
    'facade' => '{{ \Illuminate\Support\Facades\File::get("notes.txt") }}',
    'facade alias' => '{{ Artisan::call("down") }}',
    'new' => '{{ (new \SplFileObject("notes.txt"))->fgets() }}',
    'backticks' => '{{ `date` }}',
    'variable function' => '{{ $name("a") }}',
    'call on result' => '{{ ($order->callback)("a") }}',
    'variable method' => '{{ $order->$name() }}',
    'braced method' => '{{ $order->{"dele" . "te"}() }}',
    'variable static method' => '{{ Number::$name() }}',
    'string callable' => '{{ $orders->pluck("name")->map("strrev") }}',
    'built callable' => '{{ $orders->pluck("name")->each("str" . "rev") }}',
    'later callable' => '{{ $orders->when(true, "strrev") }}',
    'include' => '@include("flux::livewire.dashboard")',
    'component' => '<x-button text="a" />',
    'dynamic component' => '<x-dynamic-component :component="$name" />',
    'view factory' => '{{ $__env->make("flux::livewire.dashboard")->render() }}',
    'view factory by reference' => '{{ ($view = $__env)->getContainer() }}',
    'application' => '{{ $app->make("files") }}',
    'superglobal' => '{{ $_ENV["HOME"] }}',
    'closure' => '{{ (function () { return 1; })() }}',
    'eval' => '{{ eval("return 1;") }}',
    'string as function' => '{{ "strrev"("a") }}',
    'single quoted string as function' => "{{ 'strrev'('a') }}",
    'heredoc as function' => "{{ <<<A\nstrrev\nA('a') }}",
    'relative name' => '{{ namespace\strrev("a") }}',
    'variable variable' => '{{ ${"__env"}->getShared() }}',
    'variable of a variable' => '{{ ($n = "__env") ? $$n->getShared() : "" }}',
    'import' => '@use("Illuminate\Support\Facades\Config", "Str") {{ Str::get("app.name") }}',
    'pipe' => '{{ "a" |> "strrev" }}',
    'macro' => '{{ Str::macro("probe", "strrev") }}',
    'static callback' => '{{ Number::withLocale("de", "php_sapi_name") }}',
    'model callback' => '{{ \FluxErp\Models\Order::withoutEvents("php_sapi_name") }}',
    'model event' => '{{ \FluxErp\Models\Order::created("php_sapi_name") }}',
    'model observer' => '{{ \FluxErp\Models\Order::observe("ArrayObject") }}',
    'class wide state' => '{{ Number::useLocale("de") }}',
    'static factory' => '{{ Str::createUuidsUsing("php_sapi_name") }}',
    'stringable' => '{{ Str::of("a")->whenIsAscii("strrev") }}',
    'condition method' => '{{ $order->whenIsAscii("strrev") }}',
    'array callable' => '{{ $orders->keyBy(["Config", "get"]) }}',
    'create from item' => '{{ $orders->mapInto("ArrayObject") }}',
    'call on every item' => '{{ $orders->pluck("name")->map->call("down") }}',
    'livewire key' => '{{ \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::processElementKey("a", []) }}',
    'static property' => '{{ Number::$locale }}',
    'class wide state in another case' => '{{ Number::USELOCALE("de") }}',
    'callback of a period' => '{{ now()->daysUntil(now())->forEach("php_sapi_name") }}',
    'name of a view' => 'flux::components.print.order.order-position',
    'object cast' => '{{ ((object) ["a" => 1])->a }}',
    'magic method' => '{{ $order->__call("delete", []) }}',
]);

afterEach(function (): void {
    $guard = new ReflectionClass(TemplateGuard::class);
    foreach (['classes', 'functions'] as $property) {
        $guard->setStaticPropertyValue($property, $this->defaults[$property]);
    }
});

beforeEach(function (): void {
    $guard = new ReflectionClass(TemplateGuard::class);
    $this->defaults = [
        'classes' => $guard->getStaticPropertyValue('classes'),
        'functions' => $guard->getStaticPropertyValue('functions'),
    ];
});

test('packages can allow their own functions and classes', function (): void {
    expect(fn () => TemplateGuard::assertSafe('{{ ucwords(strrev($order->name)) }}'))
        ->toThrow(InvalidArgumentException::class);

    TemplateGuard::allowFunctions(['strrev']);
    TemplateGuard::allowClasses([Illuminate\Support\Arr::class]);

    expect(fn () => TemplateGuard::assertSafe('{{ ucwords(strrev($order->name)) }} {{ Arr::join([1, 2], ", ") }}'))
        ->not->toThrow(InvalidArgumentException::class);
});
