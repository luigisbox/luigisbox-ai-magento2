<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

use Magento\Customer\Model\Group;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * The customer groups whose prices every product carries in its price lists, when they are sent
 * (`b2b:price_lists_<market key>`, group ID => price): the first LIMIT of them by ID, NOT LOGGED IN
 * (0) included. A group past the limit has no price list of its own.
 */
class PriceGroups
{
    public const LIMIT = 100;
    /** The field holding a product's price per customer group, suffixed with the market key. */
    public const FIELD = 'b2b:price_lists';
    /** How many of the groups past the limit a warning names; the rest it counts. */
    private const LOGGED_GROUPS = 10;

    /** @var array<int, string>|null every customer group, ID => code, lowest ID first */
    private ?array $groups = null;
    /** @var int[]|null */
    private ?array $ids = null;
    /** Whether the groups past the limit were logged, which logLeftOut() does once per process. */
    private bool $loggedLeftOut = false;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return int[]
     */
    public function ids(): array
    {
        if ($this->ids === null) {
            $this->ids = array_slice(array_keys($this->groups()), 0, self::LIMIT);
        }

        return $this->ids;
    }

    /**
     * Logs the groups past the limit, if any, once per process: the first LOGGED_GROUPS by name,
     * the rest by count.
     */
    public function logLeftOut(): void
    {
        $leftOut = $this->leftOut();
        if ($leftOut === [] || $this->loggedLeftOut) {
            return;
        }
        $this->loggedLeftOut = true;
        $more = count($leftOut) - self::LOGGED_GROUPS;
        $this->logger->warning(sprintf(
            "Luigi's Box AI: the shop has %d customer groups; prices are sent for the first %d, so the "
            . 'customers of these get the prices of NOT LOGGED IN: %s%s',
            count($this->groups()),
            self::LIMIT,
            $this->describe(array_slice($leftOut, 0, self::LOGGED_GROUPS, true)),
            $more > 0 ? " and $more more" : ''
        ));
    }

    /**
     * The groups past the limit, whose customers get the prices of NOT LOGGED IN.
     *
     * @return array<int, string> group ID => code
     */
    public function leftOut(): array
    {
        return array_slice($this->groups(), self::LIMIT, null, true);
    }

    /** The group whose prices a customer of the given group gets from Luigi's Box. */
    public function forCustomerGroup(int $groupId): int
    {
        return in_array($groupId, $this->ids(), true) ? $groupId : Group::NOT_LOGGED_IN_ID;
    }

    /** Groups are read again on every build, so a new group is priced at once. */
    public function reset(): void
    {
        $this->groups = null;
        $this->ids = null;
    }

    /**
     * @return array<int, string> group ID => code, lowest ID first
     */
    private function groups(): array
    {
        if ($this->groups === null) {
            $connection = $this->resource->getConnection();
            $groups = [];
            $rows = $connection->fetchPairs(
                $connection->select()
                    ->from(
                        $this->resource->getTableName('customer_group'),
                        ['customer_group_id', 'customer_group_code']
                    )
                    ->order('customer_group_id ASC')
            );
            foreach ($rows as $id => $code) {
                $groups[(int)$id] = (string)$code;
            }
            $this->groups = $groups;
        }

        return $this->groups;
    }

    /**
     * The groups as "code (ID)", separated by commas.
     *
     * @param array<int, string> $groups group ID => code
     */
    private function describe(array $groups): string
    {
        return implode(', ', array_map(fn (int $id, string $code) => "$code ($id)", array_keys($groups), $groups));
    }
}
