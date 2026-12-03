<?php
namespace App\Domain\Quotations;

final class QuoteMoney
{
    // Synthetic development pricing only. No approved tariff or VAT determination.
    public const POLICY = 'demo-5pct-zero-tax-v1';
    public static function calculate(string $amount): array
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,7})\.[0-9]{2}\z/', $amount)) throw new \InvalidArgumentException('Use a decimal ZAR string with two decimal places.');
        [$whole,$fraction]=explode('.', $amount);
        $cents=(int)$whole*100+(int)$fraction;
        if ($cents<1) throw new \InvalidArgumentException('Freight must be positive.');
        $fee=intdiv($cents*5+50,100); // half-up to cents
        return ['freight_amount'=>self::decimal($cents),'platform_fee'=>self::decimal($fee),'tax_amount'=>'0.00'];
    }
    private static function decimal(int $cents): string { return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT); }
}
