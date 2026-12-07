<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Ramsey\Uuid\Uuid;

/**
 * Lot 11, PR 11.3 : Real 30-day profitability per workspace for Super-Admin (« Coûts et crédits »),
 * built directly on the unified credit ledger (`credit_entry`), completed orders (`order`),
 * Paystack fee assumptions, annual 12.17-month normalization, and upcoming supplier rate alerts.
 */
final class WorkspaceProfitability
{
    /** Default Paystack fee assumption when not overridden in settings (1.5 % + 100 FCFA per order). */
    public const DEFAULT_PAYSTACK_FEE_PCT = 1.5;
    public const DEFAULT_PAYSTACK_FIXED_FEE = 100;
    /** Annual subscriptions renew credits every 30 days (365 / 30 = 12.1667 windows/year, audit 06/12). */
    public const ANNUAL_WINDOWS = 365.0 / 30.0;

    /** Known scheduled supplier price changes surfaced proactively to the founder. */
    private const SCHEDULED_RATE_CHANGES = [
        [
            'line_key' => 'google/gemini-3.8-flash-tts:audio_out',
            'effective_date' => '2027-01-01',
            'summary' => 'Google double les tarifs Gemini TTS au 1er janvier 2027 (0,5→1 $ entrée, 9→18 $ Flash, 6→12 $ Flash-Lite).',
        ],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private CreditRates $rates,
        #[Inject('option.billing.paystack_fee_pct')]
        private mixed $paystackFeePct = null,
        #[Inject('option.billing.paystack_fixed_fee')]
        private mixed $paystackFixedFee = null,
    ) {
    }

    /**
     * Returns 30-day revenue, net revenue (after coupons & Paystack fees), credits spent,
     * estimated platform cost, net margin (FCFA & %), and health status per workspace.
     *
     * @return list<array<string,mixed>>
     */
    public function summary(int $days = 30): array
    {
        $db = $this->em->getConnection();
        $since = (new DateTimeImmutable("-{$days} days"))->format('Y-m-d H:i:s');
        $settings = $this->rates->settings();
        $perUsd = $settings['per_usd'];
        $fcfaPerUsd = $settings['fcfa_per_usd'];
        $defaultMargin = $settings['default_margin'];
        $feePct = is_numeric($this->paystackFeePct) && (float) $this->paystackFeePct >= 0
            ? (float) $this->paystackFeePct
            : self::DEFAULT_PAYSTACK_FEE_PCT;
        $fixedFee = is_numeric($this->paystackFixedFee) && (float) $this->paystackFixedFee >= 0
            ? (float) $this->paystackFixedFee
            : self::DEFAULT_PAYSTACK_FIXED_FEE;

        // 1. Active workspaces with their current plan snapshot & billing cycle.
        $workspaces = $db->fetchAllAssociative(
            'SELECT w.id, w.name, ps.title AS plan_title, ps.tier AS plan_tier, ps.billing_cycle, ps.price,'
            . ' ps.learner_seat_price'
            . ' FROM workspace w'
            . ' LEFT JOIN subscription s ON s.id = w.subscription_id'
            . ' LEFT JOIN plan_snapshot ps ON ps.id = s.plan_id'
            . ' ORDER BY w.name ASC'
        );

        // 2. Credits consumed in the rolling window, grouped by workspace and kind.
        $debits = [];
        $debitRows = $db->fetchAllAssociative(
            'SELECT workspace_id, kind, -SUM(amount) AS spent FROM credit_entry'
            . ' WHERE amount < 0 AND created_at >= ? GROUP BY workspace_id, kind',
            [$since],
        );
        foreach ($debitRows as $r) {
            $wsId = Uuid::fromBytes($r['workspace_id'])->toString();
            $debits[$wsId][$r['kind']] = (float) $r['spent'];
        }

        // 3. Completed paid orders in the last 365 days (monthly/one-time counted if within `$days`,
        // yearly prorated over ANNUAL_WINDOWS = 12.1667 30-day windows).
        // Coupons are deducted (matching CouponEntity::calculateDiscountedAmount) and Paystack fees
        // are only applied to orders actually settled through Paystack with a positive net amount.
        $yearSince = (new DateTimeImmutable('-365 days'))->format('Y-m-d H:i:s');
        $orderRows = $db->fetchAllAssociative(
            "SELECT o.workspace_id, o.subtotal, o.created_at, o.payment_gateway,"
            . " ps.billing_cycle, c.discount_type, c.amount AS coupon_amount"
            . " FROM `order` o"
            . " LEFT JOIN plan_snapshot ps ON ps.id = o.plan_snapshot_id"
            . " LEFT JOIN coupon c ON c.id = o.coupon_id"
            . " WHERE o.status = 'completed' AND o.subtotal > 0 AND o.created_at >= ?",
            [$yearSince],
        );
        $revenue = [];
        $fees = [];
        foreach ($orderRows as $o) {
            $wsId = Uuid::fromBytes($o['workspace_id'])->toString();
            $subtotal = (float) $o['subtotal'];
            $discountType = isset($o['discount_type']) ? (string) $o['discount_type'] : '';
            $couponAmount = isset($o['coupon_amount']) ? (float) $o['coupon_amount'] : 0.0;
            if ($discountType === 'percentage' && $couponAmount > 0.0) {
                $pct = min(100.0, $couponAmount / 100.0);
                $total = max(0.0, round($subtotal - ($subtotal * $pct / 100.0)));
            } elseif ($discountType === 'fixed' && $couponAmount > 0.0) {
                $total = max(0.0, $subtotal - $couponAmount);
            } else {
                $total = $subtotal;
            }

            $cycle = (string) ($o['billing_cycle'] ?? '');
            $gateway = strtolower(trim((string) ($o['payment_gateway'] ?? '')));
            $orderFee = ($gateway === 'paystack' && $total > 0.0)
                ? ($total * ($feePct / 100.0) + $fixedFee)
                : 0.0;

            if ($cycle === 'yearly') {
                $revenue[$wsId] = ($revenue[$wsId] ?? 0.0) + ($total / self::ANNUAL_WINDOWS);
                $fees[$wsId] = ($fees[$wsId] ?? 0.0) + ($orderFee / self::ANNUAL_WINDOWS);
            } elseif ((string) $o['created_at'] >= $since) {
                $revenue[$wsId] = ($revenue[$wsId] ?? 0.0) + $total;
                $fees[$wsId] = ($fees[$wsId] ?? 0.0) + $orderFee;
            }
        }

        // Price multiplier from Aikeedo's rule: cost = client_price / multiplier.
        $multiplier = CreditRates::priced(1.0, $defaultMargin);
        $perFranc = ($perUsd !== null && $fcfaPerUsd !== null && $fcfaPerUsd > 0)
            ? $perUsd / $fcfaPerUsd
            : null;

        $out = [];
        foreach ($workspaces as $ws) {
            $wsId = Uuid::fromBytes($ws['id'])->toString();
            $kinds = $debits[$wsId] ?? [];
            $creditsSpent = array_sum($kinds);
            $grossFcfa = round($revenue[$wsId] ?? 0.0, 2);
            $feeFcfa = round($fees[$wsId] ?? 0.0, 2);
            $netRevenueFcfa = max(0.0, round($grossFcfa - $feeFcfa, 2));

            $costUsd = ($perUsd !== null && $perUsd > 0 && $multiplier > 0)
                ? round(($creditsSpent / $perUsd) / $multiplier, 4)
                : null;
            $costFcfa = ($perFranc !== null && $perFranc > 0 && $multiplier > 0)
                ? round(($creditsSpent / $perFranc) / $multiplier, 2)
                : null;

            $netMarginFcfa = $costFcfa === null ? null : round($netRevenueFcfa - $costFcfa, 2);
            $marginPct = ($netMarginFcfa !== null && $netRevenueFcfa > 0)
                ? round(($netMarginFcfa / $netRevenueFcfa) * 100.0, 1)
                : ($netMarginFcfa !== null && $costFcfa > 0 ? -100.0 : null);

            $health = 'healthy';
            if ($netRevenueFcfa <= 0.0 && $creditsSpent <= 0.0) {
                $health = 'idle';
            } elseif ($netMarginFcfa !== null && $netMarginFcfa < 0) {
                $health = 'loss';
            } elseif ($marginPct !== null && $marginPct < 20.0) {
                $health = 'thin';
            }

            $out[] = [
                'workspace_id' => $wsId,
                'name' => (string) $ws['name'],
                'plan_title' => $ws['plan_title'] ?? null,
                'tier' => PlanEntitlements::normalizeTier($ws['plan_tier'] ?? null),
                'billing_cycle' => $ws['billing_cycle'] ?? null,
                'gross_revenue_fcfa' => $grossFcfa,
                'paystack_fees_fcfa' => $feeFcfa,
                'net_revenue_fcfa' => $netRevenueFcfa,
                'credits_spent' => round($creditsSpent, 4),
                'cost_usd' => $costUsd,
                'cost_fcfa' => $costFcfa,
                'net_margin_fcfa' => $netMarginFcfa,
                'margin_pct' => $marginPct,
                'health' => $health,
                'kinds' => $kinds,
            ];
        }

        // Sort worst margin first so unprofitable workspaces stand out immediately.
        usort($out, static fn(array $a, array $b): int => ($a['net_margin_fcfa'] ?? 0) <=> ($b['net_margin_fcfa'] ?? 0));

        return $out;
    }

    /**
     * Returns active or upcoming (within 45 days) supplier rate change alerts.
     *
     * @return list<array{line_key:string,effective_date:string,days_until:int,summary:string}>
     */
    public function rateAlerts(?DateTimeImmutable $now = null): array
    {
        $today = $now ?? new DateTimeImmutable('today');
        $alerts = [];
        foreach (self::SCHEDULED_RATE_CHANGES as $item) {
            $eff = new DateTimeImmutable($item['effective_date']);
            $days = (int) $today->diff($eff)->format('%r%a');
            if ($days <= 45 && $days >= -30) {
                $alerts[] = [
                    'line_key' => $item['line_key'],
                    'effective_date' => $item['effective_date'],
                    'days_until' => $days,
                    'summary' => $item['summary'],
                ];
            }
        }

        return $alerts;
    }
}
