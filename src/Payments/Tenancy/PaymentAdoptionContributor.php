<?php

declare(strict_types=1);

namespace Thallo\Core\Payments\Tenancy;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Exceptions\DatabaseException;
use Thallo\Tenancy\Adoption\AdoptionRefusedException;
use Thallo\Tenancy\Adoption\AdoptsLate;
use Thallo\Tenancy\System\SystemFlags;

/**
 * Payments' part in enable-time adoption. The flip that widens the schema runs every contributor
 * inside its own transaction, so payments' unassigned rows reach the default workspace at the same
 * instant payments start resolving it — never before, never after — and a key the workspace already
 * holds, or a row another workspace owns, refuses the flip instead of merging silently
 * ({@see PaymentTenancyAdoption::apply()}).
 *
 * Payvia's own TenantAdopter is not reused: it refuses outright once any other workspace has rows,
 * so it cannot also serve the repair of sites enabled before this contributor existed.
 */
final class PaymentAdoptionContributor implements AdoptsLate
{
    public const ID = 'thallo.payments';

    private const REPAIR = 'thallo:tenancy:payments:repair';
    /** insufficient_privilege: the site runs as a user that does not own the tables. */
    private const NO_RIGHT = '42501';
    /** Short, as someone waits for the answer, and a lock that is not free is tried more than once. */
    private const LATE_LOCK_TIMEOUT_MS = 2000;

    public function __construct(
        private readonly PaymentTenancyAdoption $adoption,
        private readonly SystemFlags $flags,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    /**
     * What Payvia registers with the tenancy backstop itself, which FinalizationProbe checks before
     * ON. Adoption moves more than this — {@see PaymentTables::workspaceOwned()} — but a table Payvia
     * does not register here would block every enablement.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        return PaymentTables::backstopRegistered();
    }

    /**
     * In the flip a refusal fails the enablement at its confirm stage: the flip rolled back, the
     * schema is not recorded as widened — so the payments repair, which needs workspaces on, is no way
     * out — and the write barrier stays up. The message says so and names the way on. Once the site
     * has workspaces, adoption runs when Payments is switched on, and the repair command is the way on.
     */
    public function adopt(ApplicationContext $context, string $tenantUuid): void
    {
        if ($this->flags->schemaState() === 'widened') {
            $this->adoptLate($tenantUuid);
            return;
        }
        try {
            $this->adoption->apply($tenantUuid);
        } catch (PaymentAdoptionRefusedException $refused) {
            throw $refused->withRecovery(
                'Enablement stopped at the confirm stage, and content stays read-only until it '
                . 'finishes. Correct or remove these rows (check each against your payment provider '
                . 'first), then run php glueful thallo:tenancy:enable --retry.'
            );
        }
    }

    public function unfinished(): ?string
    {
        $unfinished = $this->adoption->unfinished();
        if ($unfinished === null) {
            return null;
        }
        $rows = $unfinished['rows'];
        if ($rows === 0) {
            return 'The database does not refuse a payment with no workspace yet. Payments works without that; '
                . 'php glueful ' . self::REPAIR . ' --apply adds it, with a database user that owns the tables.';
        }

        return $rows . ($rows === 1 ? ' payment row' : ' payment rows') . ' from before this site had workspaces '
            . ($rows === 1 ? 'belongs' : 'belong') . ' to no workspace and ' . ($rows === 1 ? 'is' : 'are')
            . ' not shown. php glueful ' . self::REPAIR . ' lists ' . ($rows === 1 ? 'it' : 'them') . '.';
    }

    /** Payments' webhooks take a row's workspace from the row itself, so they must not hold one that moves. */
    public function closesTheGate(): bool
    {
        return true;
    }

    private function adoptLate(string $tenantUuid): void
    {
        $left = (string) $this->unfinished();
        try {
            $this->adoption->apply($tenantUuid, self::LATE_LOCK_TIMEOUT_MS);
        } catch (PaymentAdoptionRefusedException $refused) {
            throw new AdoptionRefusedException(
                'Payments works, but ' . $left . ' This could not join the first workspace, because it clashes '
                . 'with payments that are in a workspace already. Nothing was moved or deleted.',
                previous: $refused,
            );
        } catch (\PDOException $e) {
            if (DatabaseException::extractSqlState($e) !== self::NO_RIGHT) {
                throw $e;
            }
            throw new AdoptionRefusedException(
                'Payments works, but the database user has no right to change the payments tables. ' . $left,
                previous: $e,
            );
        }
    }
}
