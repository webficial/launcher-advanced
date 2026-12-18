<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Api;

/** The launcher owns the index lifecycle, not the storefront search adapter. */
interface SearchEngineInterface
{
    /**
     * Return ranked hits from a single catalog alias.
     *
     * @param string $alias
     * @param array $body
     */
    public function search(string $alias, array $body): array;

    /**
     * Map each alias to its hits, or null for a failed sub-search.
     *
     * @param array $requests
     */
    public function searchMany(array $requests): array;

    /**
     * Create an unpublished generation using the supplied mapping.
     *
     * @param string $index
     * @param array $body
     */
    public function create(string $index, array $body): void;

    /**
     * Reject ambiguous or foreign alias targets before writing.
     *
     * @param string $alias
     */
    public function targets(string $alias): array;

    /**
     * Upsert documents keyed by entity ID and remove missing IDs.
     *
     * @param string $index
     * @param array $documents
     * @param array $deleted
     */
    public function bulk(string $index, array $documents, array $deleted): void;

    /**
     * Make writes visible before count verification.
     *
     * @param string $index
     */
    public function refresh(string $index): void;

    /**
     * Count visible documents in one generation.
     *
     * @param string $index
     */
    public function count(string $index): int;

    /**
     * Switch generations in one alias update.
     *
     * @param string $alias
     * @param string $index
     * @param array $previous
     */
    public function publish(string $alias, string $index, array $previous): void;
}
