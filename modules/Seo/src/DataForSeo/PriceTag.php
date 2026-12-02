<?php

namespace Modules\Seo\DataForSeo;

use App\Models\User;

/**
 * How a button that spends money says so: the price in its label, and what
 * is left of the caps when the pointer rests on it. Read-only; BudgetGuard
 * still decides whether a purchase goes through.
 */
class PriceTag
{
    /** @var array<string, float> spend this month by feature, read once */
    private ?array $spent = null;

    private ?float $totalSpent = null;

    private ?float $personSpent = null;

    public function __construct(private readonly BudgetGuard $budget, private readonly ?User $user = null) {}

    public function forUser(?User $user): self
    {
        return new self($this->budget, $user);
    }

    /** "$0.04", "$0.012", "$1.50": two decimals unless the price needs more to be honest. */
    public static function money(float $usd): string
    {
        $usd = max(0.0, $usd);
        if ($usd > 0 && $usd < 0.0001) {
            return 'under $0.0001';
        }

        foreach ([2, 3, 4] as $decimals) {
            if (abs(round($usd, $decimals) - $usd) < 0.000005) {
                return '$'.number_format($usd, $decimals);
            }
        }

        return '$'.number_format($usd, 4);
    }

    /**
     * The price as it reads in a button: "≈ $0.04", "up to $0.60",
     * "≈ $0.0026 a keyword a month", or "Free".
     *
     * @param  'about'|'up_to'  $kind
     */
    public static function tag(?float $usd, string $kind = 'about', ?string $unit = null): string
    {
        if ($usd === null || $usd <= 0) {
            return 'Free';
        }

        return ($kind === 'up_to' ? 'up to ' : '≈ ').self::money($usd).($unit !== null ? ' '.$unit : '');
    }

    /**
     * What is left of the caps this month, for the button's hover text.
     */
    public function hint(?string $feature, ?float $usd = null): string
    {
        if ($feature === null || ! Feature::exists($feature)) {
            return 'Free: uses data Control already has. Spends nothing.';
        }

        $this->load();

        $featureLeft = max(0.0, $this->budget->featureCap($feature) - ($this->spent[$feature] ?? 0.0));
        $totalLeft = max(0.0, $this->budget->totalCap() - (float) $this->totalSpent);

        $parts = [
            sprintf('%s: $%.2f left of its $%.2f cap this month.', Feature::label($feature), $featureLeft, $this->budget->featureCap($feature)),
            sprintf('All DataForSEO: $%.2f left of $%.2f.', $totalLeft, $this->budget->totalCap()),
        ];

        $left = min($featureLeft, $totalLeft);
        if ($this->personSpent !== null) {
            $personLeft = max(0.0, $this->budget->personAllowance() - $this->personSpent);
            $parts[] = sprintf('Your allowance: $%.2f left of $%.2f.', $personLeft, $this->budget->personAllowance());
            $left = min($left, $personLeft);
        }

        if ($usd !== null && $usd > $left + 0.000001) {
            $parts[] = 'This costs more than what is left, so it will be refused.';
        }

        return implode(' ', $parts);
    }

    private function load(): void
    {
        if ($this->spent !== null) {
            return;
        }

        $this->spent = [];
        foreach ($this->budget->summary() as $row) {
            $this->spent[$row['feature']] = (float) $row['spent'];
        }
        $this->totalSpent = $this->budget->spentThisMonth();
        // Admins have no personal allowance.
        $this->personSpent = $this->user !== null && ! $this->user->isAdmin()
            ? $this->budget->spentThisMonth(null, $this->user->id)
            : null;
    }
}
