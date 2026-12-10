<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Model;

/**
 * One object's document in a catalog, merged from its documents in the catalog's store views
 * and the fingerprint sent as its `@version`.
 *
 * Each store view is a market of the catalog, named by its market key. Text and attributes come
 * from the first store view holding the object, the fields whose value is a store view's own are
 * sent only suffixed with its market key (`price_de`), also in a catalog of one store view, and
 * `markets` lists the market keys of the store views holding the object.
 */
class CatalogDocument
{
    /** The store views holding the object, by market key. */
    public const MARKETS = 'markets';
    /** Fields of a product whose value is a store view's own. */
    public const PRODUCT_STORE_VIEW_FIELDS = [
        'url', 'image_link', 'price', 'price_excl_tax', 'price_incl_tax', 'price_old', 'price_old_excl_tax',
        'price_old_incl_tax', 'price_from', 'price_from_excl_tax', 'price_from_incl_tax', 'currency', 'availability',
        'stock_band', 'labels',
    ];
    /** Fields of other objects whose value is a store view's own. */
    private const STORE_VIEW_FIELDS = [
        Queue::TYPE_CATEGORY => ['url'],
        Queue::TYPE_ARTICLE => ['url', 'image_link'],
        Queue::TYPE_BRAND => [],
    ];

    /**
     * The object's entry in the catalog from its entry in each of the catalog's store views: null
     * (delete) when no store view holds it, an error when any store view failed to build it, two
     * give it different `@id`s, or the merged document holds a value JSON cannot (NaN, INF).
     *
     * @param array<string, array{document: array}|array{error: string}|null> $entries
     *     market key => the object's entry in its store view, for every store view of the catalog in its order
     * @return array{document: array, fingerprint: string}|array{error: string}|null
     */
    public function merge(string $objectType, array $entries): ?array
    {
        $errors = [];
        $documents = [];
        foreach ($entries as $market => $entry) {
            if (isset($entry['error'])) {
                $errors[] = $market . ': ' . $entry['error'];
            } elseif ($entry !== null) {
                $documents[$market] = $entry['document'];
            }
        }
        if ($errors !== []) {
            return ['error' => implode('; ', $errors)];
        }
        if ($documents === []) {
            return null;
        }
        $ids = array_unique(array_column($documents, '@id'));
        if (count($ids) > 1) {
            return ['error' => 'Its store views give it different @ids: ' . implode(', ', array_map(
                fn (int|string $market, array $document) => $market . ': ' . $document['@id'],
                array_keys($documents),
                $documents
            ))];
        }
        $document = $this->merged($objectType, $documents);
        if (is_string($document)) {
            return ['error' => $document];
        }

        try {
            // Encoded as it is sent, so its fingerprint is that of what was sent.
            $json = json_encode($document, Client::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return ['error' => 'It cannot be sent as JSON: ' . $e->getMessage()];
        }

        return ['document' => $document, 'fingerprint' => $this->hash($json)];
    }

    /** The first 16 hex characters of SHA-256 over the JSON-encoded document. */
    private function hash(string $json): string
    {
        return substr(hash('sha256', $json), 0, 16);
    }

    /** The field holding a market's own value of a field. */
    public function suffixed(string $field, string $marketKey): string
    {
        return $field . '_' . $marketKey;
    }

    /**
     * The fields a market's own values of every object type are sent as. The customer groups' price
     * lists are left out: they never name another market's field or a public attribute.
     *
     * @return string[]
     */
    public function marketFields(string $marketKey): array
    {
        return array_map(fn (string $field) => $this->suffixed($field, $marketKey), self::PRODUCT_STORE_VIEW_FIELDS);
    }

    /**
     * The merged document, or why it cannot be merged: a market's own field would replace a field
     * the document already has.
     *
     * @param array<string, array> $documents market key => document, of the store views holding the object
     */
    private function merged(string $objectType, array $documents): array|string
    {
        $ownFields = self::STORE_VIEW_FIELDS[$objectType] ?? self::PRODUCT_STORE_VIEW_FIELDS;
        $document = [];
        foreach (reset($documents) as $field => $value) {
            if (!$this->isOwn($field, $ownFields)) {
                $document[$field] = $value;
            }
        }
        $categories = [];
        foreach ($documents as $storeDocument) {
            $categories = [...$categories, ...($storeDocument['@category'] ?? [])];
        }
        if ($categories !== []) {
            $categories = array_values(array_unique($categories));
            sort($categories);
            $document['@category'] = $categories;
        }
        $document[self::MARKETS] = array_map('strval', array_keys($documents));
        foreach ($documents as $market => $storeDocument) {
            foreach ($storeDocument as $field => $value) {
                if (!$this->isOwn($field, $ownFields)) {
                    continue;
                }
                $name = $this->suffixed($field, (string)$market);
                if (array_key_exists($name, $document)) {
                    return sprintf(
                        'Market %s would send its %s as %s, a field the document already has; give its store '
                        . 'view another market key, agreed with Luigi\'s Box support once the catalog has synced',
                        $market,
                        $field,
                        $name
                    );
                }
                $document[$name] = $value;
            }
        }

        return $document;
    }

    /**
     * Whether the field holds a store view's own value: one of the type's own fields, or the
     * customer groups' price lists.
     *
     * @param string[] $ownFields
     */
    private function isOwn(string $field, array $ownFields): bool
    {
        return in_array($field, $ownFields, true) || $field === PriceGroups::FIELD;
    }
}
