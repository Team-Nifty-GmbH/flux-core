<?php

namespace FluxErp\View\Printing\Address;

use FluxErp\Models\Address;
use FluxErp\Models\Tenant;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\View;

class AddressLabel extends PrintableView
{
    public function __construct(public Address $address) {}

    public static function shouldForceRecreate(): bool
    {
        return true;
    }

    public function render(): View
    {
        $tenant = data_get($this->sharedPrintData, 'tenant');
        $addressWidth = $tenant?->logo_small ? 122 : 200;

        return view('print::address.address-label', [
            'model' => $this->address,
            'addressFontSize' => $this->fitFontSize(
                $this->address->postal_address,
                7.5,
                $addressWidth,
                49
            ),
            'addressWidth' => $addressWidth,
            'senderFontSize' => $this->fitFontSize(
                [$tenant?->postal_address_one_line ?? ''],
                6,
                200,
                7
            ),
        ]);
    }

    public function getFileName(): string
    {
        return $this->getSubject();
    }

    public function getModel(): ?Model
    {
        $this->address?->setRelation(
            'tenant',
            resolve_static(Tenant::class, 'query')
                ->whereKey($this->address->getTenantId())
                ->first()
        );

        return $this->address;
    }

    public function getSubject(): string
    {
        return __('Address Label') . ' ' . $this->address->name;
    }

    public function shouldStore(): bool
    {
        return false;
    }

    protected function countLines(array $lines, float $fontSize, float $width): int
    {
        $count = 0;

        foreach ($lines as $line) {
            $count++;
            $used = 0;

            foreach (explode(' ', $line) as $word) {
                $length = $this->estimateTextWidth($word . ' ', $fontSize);

                if ($used > 0 && $used + $length > $width) {
                    $count++;
                    $used = 0;
                }

                $count += (int) floor($length / $width);
                $used += fmod($length, $width);
            }
        }

        return $count;
    }

    protected function estimateTextWidth(string $text, float $fontSize): float
    {
        return $fontSize * (
            mb_strlen($text) * 0.6
            + preg_match_all('/\p{Lu}/u', $text) * 0.14
            + preg_match_all('/[MWmw@]/', $text) * 0.35
        );
    }

    /**
     * Largest font size up to the given one that keeps all lines within width and height, everything in pt.
     */
    protected function fitFontSize(array $lines, float $fontSize, float $width, float $height): float
    {
        while ($fontSize > 3 && $this->countLines($lines, $fontSize, $width) * $fontSize * 1.13 > $height) {
            $fontSize -= 0.25;
        }

        return $fontSize;
    }

    protected function getPageCss(): array
    {
        return [
            'margin' => [
                'top' => 5,
                'right' => 15,
                'bottom' => 5,
                'left' => 15,
            ],
        ];
    }

    protected function getPaperSize(): array
    {
        return [0, 0, 252.28, 79.37];
    }

    protected function renderFooter(): bool
    {
        return false;
    }

    protected function renderHeader(): bool
    {
        return false;
    }
}
