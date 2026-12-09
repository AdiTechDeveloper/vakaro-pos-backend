<?php

namespace App\Services;

use App\Models\DailyReportSetting;

/**
 * Turns the numbers of DailySalesReportService into the WhatsApp message.
 * WhatsApp formatting: *bold*, _italic_.
 */
class DailyReportMessageFormatter
{
    private const LABELS = [
        'en' => [
            'title' => 'Daily Sales Report',
            'closed' => 'Closed at',
            'sales' => 'Sales',
            'bills' => 'bills',
            'avg' => 'Avg bill',
            'profit' => 'Profit',
            'margin' => 'margin',
            'returns' => 'Returns processed',
            'collections' => 'Collections',
            'cash' => 'Cash',
            'online' => 'UPI / Card / Online',
            'wallet' => 'Wallet',
            'credit' => 'Credit given (due)',
            'expenses' => 'Expenses',
            'branches' => 'Branch-wise sales',
            'top' => 'Top products',
            'no_sales' => 'No sales were recorded today.',
            'footer' => 'Sent automatically by Vakaro POS',
        ],
        'hinglish' => [
            'title' => 'Aaj ki Sales Report',
            'closed' => 'Dukaan band',
            'sales' => 'Sales',
            'bills' => 'bills',
            'avg' => 'Average bill',
            'profit' => 'Profit',
            'margin' => 'margin',
            'returns' => 'Return (aaj)',
            'collections' => 'Collection',
            'cash' => 'Cash',
            'online' => 'UPI / Card / Online',
            'wallet' => 'Wallet',
            'credit' => 'Udhaar diya (baaki)',
            'expenses' => 'Kharcha',
            'branches' => 'Branch-wise sales',
            'top' => 'Top products',
            'no_sales' => 'Aaj koi sale record nahi hui.',
            'footer' => 'Vakaro POS se apne aap bheja gaya',
        ],
    ];

    /** Flags taken from the store settings (and the recipient's profit permission). */
    public static function optionsFrom(DailyReportSetting $s, bool $recipientCanSeeProfit = true): array
    {
        return [
            'language' => $s->language ?: 'en',
            'show_profit' => (bool) $s->show_profit && $recipientCanSeeProfit,
            'show_payments' => (bool) $s->show_payments,
            'show_returns' => (bool) $s->show_returns,
            'show_expenses' => (bool) $s->show_expenses,
            'show_dues' => (bool) $s->show_dues,
            'show_top_products' => (bool) $s->show_top_products,
            'show_branch_breakdown' => (bool) $s->show_branch_breakdown,
        ];
    }

    public function format(array $d, array $o): string
    {
        $L = self::LABELS[$o['language'] ?? 'en'] ?? self::LABELS['en'];

        $name = $d['store_name'].($d['branch_name'] ? ' - '.$d['branch_name'] : '');

        $out = [];
        $out[] = '📊 *'.$L['title'].'*';
        $out[] = '🏪 *'.$name.'*';
        $out[] = '📅 '.$d['date']->format('D, d M Y').'  ·  '.$L['closed'].' '.$d['closing_label'];
        $out[] = '';

        if ($d['bills'] === 0) {
            $out[] = $L['no_sales'];
        } else {
            $out[] = '💰 *'.$L['sales'].':* '.self::inr($d['sales']).'  ('.$d['bills'].' '.$L['bills'].')';
            $out[] = '🧾 '.$L['avg'].': '.self::inr($d['avg_bill']);

            if ($o['show_profit']) {
                $out[] = '📈 *'.$L['profit'].':* '.self::inr($d['profit']).'  ('.$d['margin'].'% '.$L['margin'].')';
            }
        }

        if ($o['show_returns'] && $d['returns_count'] > 0) {
            $out[] = '↩️ *'.$L['returns'].':* '.self::inr($d['returns_amount']).'  ('.$d['returns_count'].')';
        }

        if ($d['bills'] > 0 && ($o['show_payments'] || ($o['show_dues'] && $d['credit_given'] > 0))) {
            $out[] = '';
            $out[] = '💳 *'.$L['collections'].'*';

            if ($o['show_payments']) {
                $out[] = '• '.$L['cash'].': '.self::inr($d['cash']);
                $out[] = '• '.$L['online'].': '.self::inr($d['online']);
                if ($d['wallet'] > 0) {
                    $out[] = '• '.$L['wallet'].': '.self::inr($d['wallet']);
                }
            }
            if ($o['show_dues'] && $d['credit_given'] > 0) {
                $out[] = '• '.$L['credit'].': '.self::inr($d['credit_given']);
            }
        }

        if ($o['show_expenses'] && $d['expenses_amount'] > 0) {
            $out[] = '';
            $out[] = '💸 *'.$L['expenses'].':* '.self::inr($d['expenses_amount']).'  ('.$d['expenses_count'].')';
        }

        if ($o['show_branch_breakdown'] && count($d['branches']) > 1) {
            $out[] = '';
            $out[] = '🏬 *'.$L['branches'].'*';
            foreach ($d['branches'] as $b) {
                $out[] = '• '.$b['name'].': '.self::inr($b['sales']).' ('.$b['bills'].' '.$L['bills'].')';
            }
        }

        if ($o['show_top_products'] && ! empty($d['top_products'])) {
            $out[] = '';
            $out[] = '🏆 *'.$L['top'].' ('.count($d['top_products']).')*';
            foreach ($d['top_products'] as $i => $p) {
                $out[] = ($i + 1).'. '.$p['name'].' - '.self::qty($p['qty']).' - '.self::inr($p['amount']);
            }
        }

        $out[] = '';
        $out[] = '_'.$L['footer'].'_';

        return implode("\n", $out);
    }

    /**
     * Values for an approved WhatsApp *template*, in this fixed order:
     *   {{1}} store / branch   {{2}} date        {{3}} sales        {{4}} bills count   {{5}} profit
     *   {{6}} cash             {{7}} online      {{8}} credit given {{9}} expenses      {{10}} returns
     */
    public function templateParams(array $d, array $o): array
    {
        return [
            $d['store_name'].($d['branch_name'] ? ' - '.$d['branch_name'] : ''),
            $d['date']->format('d M Y'),
            self::inr($d['sales']),
            (string) $d['bills'],
            $o['show_profit'] ? self::inr($d['profit']) : '-',
            self::inr($d['cash']),
            self::inr($d['online']),
            self::inr($d['credit_given']),
            self::inr($d['expenses_amount']),
            self::inr($d['returns_amount']),
        ];
    }

    /** 1234567.5 -> ₹12,34,567.50 (Indian grouping, no ".00"). */
    public static function inr(float $n): string
    {
        $neg = $n < 0;
        [$int, $dec] = explode('.', number_format(abs($n), 2, '.', ''));

        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);

        if ($rest !== '') {
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $last3 = $rest.','.$last3;
        }

        return ($neg ? '-' : '').'₹'.$last3.($dec !== '00' ? '.'.$dec : '');
    }

    private static function qty(float $q): string
    {
        return rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.').' pcs';
    }
}