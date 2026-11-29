<?php

namespace App\Modules\Marketplace\Support;

use Carbon\CarbonInterface;

/** Bangla display helpers for the public marketplace: numerals, dates, times and taka amounts. Display only. */
final class Bangla
{
    private const DIGITS = ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'];

    private const MONTHS = [1 => 'জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];

    /** OD-046: short month for date badges ("২৭ ডিসে"). */
    private const MONTHS_SHORT = [1 => 'জানু', 'ফেব্রু', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগ', 'সেপ্টে', 'অক্টো', 'নভে', 'ডিসে'];

    /** Carbon dayOfWeek: 0 = Sunday. */
    private const WEEKDAYS = ['রবিবার', 'সোমবার', 'মঙ্গলবার', 'বুধবার', 'বৃহস্পতিবার', 'শুক্রবার', 'শনিবার'];

    private const WEEKDAYS_SHORT = ['রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহঃ', 'শুক্র', 'শনি'];

    public static function digits(int|string $value): string
    {
        return strtr((string) $value, self::DIGITS);
    }

    public static function month(CarbonInterface $date): string
    {
        return self::MONTHS[$date->month];
    }

    public static function monthShort(CarbonInterface $date): string
    {
        return self::MONTHS_SHORT[$date->month];
    }

    public static function weekday(CarbonInterface $date, bool $short = false): string
    {
        return ($short ? self::WEEKDAYS_SHORT : self::WEEKDAYS)[$date->dayOfWeek];
    }

    /** "১২ ডিসেম্বর" */
    public static function dayMonth(CarbonInterface $date): string
    {
        return self::digits($date->day).' '.self::month($date);
    }

    /** "ডিসেম্বর ২০২৬" */
    public static function monthYear(CarbonInterface $date): string
    {
        return self::month($date).' '.self::digits($date->year);
    }

    /** Spoken Bangla clock time: "সন্ধ্যা ৭:৩০", "সকাল ১০:০০", "রাত ১২:১৫". */
    public static function time(CarbonInterface $date): string
    {
        $h = $date->hour;
        $part = match (true) {
            $h >= 4 && $h < 6 => 'ভোর',
            $h >= 6 && $h < 12 => 'সকাল',
            $h >= 12 && $h < 15 => 'দুপুর',
            $h >= 15 && $h < 18 => 'বিকাল',
            $h >= 18 && $h < 20 => 'সন্ধ্যা',
            default => 'রাত',
        };
        $h12 = $h % 12 === 0 ? 12 : $h % 12;

        return $part.' '.self::digits($h12.':'.str_pad((string) $date->minute, 2, '0', STR_PAD_LEFT));
    }

    /**
     * Taka amount from minor units (paisa) with Bangladeshi grouping: 12500000 → "৳১,২৫,০০০".
     * Paisa are shown only when present: 120050 → "৳১,২০০.৫০".
     */
    public static function taka(int $minor): string
    {
        $whole = intdiv(abs($minor), 100);
        $paisa = abs($minor) % 100;
        $s = (string) $whole;
        if (strlen($s) > 3) {
            $head = substr($s, 0, -3);
            $head = preg_replace('/\B(?=(\d{2})+$)/', ',', $head);
            $s = $head.','.substr($s, -3);
        }
        if ($paisa > 0) {
            $s .= '.'.str_pad((string) $paisa, 2, '0', STR_PAD_LEFT);
        }

        return ($minor < 0 ? '-' : '').'৳'.self::digits($s);
    }

    /** "৩টি" */
    public static function count(int $n): string
    {
        return self::digits($n).'টি';
    }
}
