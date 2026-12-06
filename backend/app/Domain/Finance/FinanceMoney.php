<?php
namespace App\Domain\Finance;
final class FinanceMoney {
    // 14,2 schema: at most twelve integral digits; no floating point.
    public static function cents(string $value): int {
        if(!preg_match('/\A(-?)(0|[1-9][0-9]{0,11})\.([0-9]{2})\z/',$value,$m)) throw new \InvalidArgumentException('Invalid decimal money.');
        return ($m[1]==='-'?-1:1)*((int)$m[2]*100+(int)$m[3]);
    }
    public static function decimal(int $cents): string {
        return ($cents<0?'-':'').intdiv(abs($cents),100).'.'.str_pad((string)(abs($cents)%100),2,'0',STR_PAD_LEFT);
    }
}
