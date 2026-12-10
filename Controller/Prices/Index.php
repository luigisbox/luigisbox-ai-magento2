<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Controller\Prices;

use LuigisboxAi\Integration\Controller\ErrorResponse;
use LuigisboxAi\Integration\Model\Client;
use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\CustomerPrices;
use LuigisboxAi\Integration\Model\PriceGroups;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * `GET /lbx/prices?ids=product/123&ids=product/456`: what the logged-in customer pays for products
 * of this store view's catalog, prices of their own included. Each `@id` is a
 * value of its own `ids`, taken whole, so one may contain a comma (SKU or URL identity). Answered
 * only while the store view is synced and sends customer group prices, and only to a logged-in
 * customer: a guest's or a group's prices are in the catalog.
 */
class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly HttpRequest $request,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerSession $customerSession,
        private readonly Config $config,
        private readonly PriceGroups $priceGroups,
        private readonly CustomerPrices $customerPrices,
        private readonly ErrorResponse $errorResponse,
    ) {
    }

    public function execute(): Json
    {
        $result = $this->jsonFactory->create();
        // The answer depends on the visitor: kept by no page cache, proxy or browser cache.
        $result->setHeader('Cache-Control', 'no-store, private', true);
        $result->setHeader('X-Request-ID', $this->errorResponse->requestId(), true);
        try {
            return $this->answer($result);
        } catch (\Throwable $e) {
            return $this->errorResponse->unavailable($result, $e);
        }
    }

    private function answer(Json $result): Json
    {
        $store = $this->storeManager->getStore();
        if (!$this->config->isStoreViewSynced((int)$store->getId())) {
            return $this->errorResponse->set($result, 404, "This store view is not synced to Luigi's Box");
        }
        if (!$this->config->isGroupPricesEnabled()) {
            return $this->errorResponse->set($result, 404, "This shop sends Luigi's Box no customer prices");
        }
        if (!$this->customerSession->isLoggedIn()) {
            // A 401 names how to authenticate; no scheme is registered for a session cookie.
            $result->setHeader('WWW-Authenticate', 'Session', true);

            return $this->errorResponse->set($result, 401, 'Only a logged-in customer has prices of their own');
        }
        $ids = $this->ids();
        $problem = $this->idsProblem($ids);
        if ($problem !== null) {
            return $this->errorResponse->set(
                $result,
                422,
                'Request validation failed',
                ['validation_errors' => [$problem]]
            );
        }

        // Encoded as the documents are, so a price is a float as in the catalog.
        return $result->setJsonData((string)json_encode([
            'currency' => (string)$store->getCurrentCurrencyCode(),
            // A string, as in the price lists' keys and the token's claim.
            'price_group' => (string)$this->priceGroups->forCustomerGroup(
                (int)$this->customerSession->getCustomerGroupId()
            ),
            // An object even when empty, so the answer has one shape.
            'prices' => (object)$this->customerPrices->of($store, $ids),
        ], Client::JSON_FLAGS));
    }

    /**
     * The values of every `ids` in the query string, each taken whole, in their order, without
     * repeats or empty ones; null when the query string names `ids[]` (or `ids[…]`).
     *
     * @return string[]|null
     */
    private function ids(): ?array
    {
        $ids = [];
        $query = (string)$this->request->getServer('QUERY_STRING');
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (str_starts_with($name, 'ids[')) {
                return null;
            }
            if ($name === 'ids') {
                $ids[] = trim(urldecode($value));
            }
        }

        return array_values(array_unique(array_filter($ids, fn (string $id) => $id !== '')));
    }

    /**
     * What is wrong with the `@id`s asked for, as a validation error, or null when nothing is.
     *
     * @param string[]|null $ids ids()
     * @return array{loc: string[], msg: string, type: string}|null
     */
    private function idsProblem(?array $ids): ?array
    {
        $example = '?ids=product/123&ids=product/456';
        if ($ids === null) {
            return [
                'loc' => ['query', 'ids[]'],
                'msg' => "Name each product in an ids of its own, such as $example; ids[] is not accepted",
                'type' => 'extra_forbidden',
            ];
        }
        if ($ids === []) {
            return [
                'loc' => ['query', 'ids'],
                'msg' => 'Name 1 to ' . CustomerPrices::LIMIT . " products, such as $example",
                'type' => 'missing',
            ];
        }
        if (count($ids) > CustomerPrices::LIMIT) {
            return [
                'loc' => ['query', 'ids'],
                'msg' => 'Name at most ' . CustomerPrices::LIMIT . ' products; ' . count($ids) . ' were named',
                'type' => 'too_long',
            ];
        }

        return null;
    }
}
