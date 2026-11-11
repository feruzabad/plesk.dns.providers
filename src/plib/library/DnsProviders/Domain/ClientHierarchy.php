<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Domain;

use InvalidArgumentException;

final class ClientHierarchy
{
    /** @var array<int, ClientNode> */
    private array $nodes;

    public function __construct(ClientNode ...$nodes)
    {
        $this->nodes = [];

        foreach ($nodes as $node) {
            $this->nodes[$node->id->value] = $node;
        }
    }

    public function node(ClientId $id): ClientNode
    {
        if (!array_key_exists($id->value, $this->nodes)) {
            throw new InvalidArgumentException(sprintf('Unknown Plesk client ID %d.', $id->value));
        }

        return $this->nodes[$id->value];
    }

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /**
     * Only administrators and resellers that still exist may own connections.
     */
    public function canOwnConnections(ClientId $id): bool
    {
        $node = $this->nodes[$id->value] ?? null;

        return $node !== null && $node->type !== ClientType::Customer;
    }

    public function hostingProvider(ClientId $owner): ClientId
    {
        $node = $this->node($owner);

        if ($node->type !== ClientType::Customer) {
            return $node->id;
        }

        $current = $node;

        while ($current->parentId !== null) {
            $parent = $this->node($current->parentId);

            if ($parent->type === ClientType::Reseller || $parent->type === ClientType::Admin) {
                return $parent->id;
            }

            $current = $parent;
        }

        throw new InvalidArgumentException(sprintf('Customer %d has no administrator or reseller ancestor.', $owner->value));
    }
}
