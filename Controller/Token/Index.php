<?php
declare(strict_types=1);

namespace LuigisboxAi\Integration\Controller\Token;

use LuigisboxAi\Integration\Controller\ErrorResponse;
use LuigisboxAi\Integration\Model\CatalogDocument;
use LuigisboxAi\Integration\Model\Config;
use LuigisboxAi\Integration\Model\PriceGroups;
use LuigisboxAi\Integration\Model\StorefrontTokens;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * `GET /lbx/token`: a browser token that reads this store view's catalog with the prices of the
 * visitor's customer group, and of no other, in OAuth's token shape. Answered
 * only where both Send customer group prices and the customer group token setting are on, and
 * while the store view is synced.
 */
class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerSession $customerSession,
        private readonly Config $config,
        private readonly PriceGroups $priceGroups,
        private readonly StorefrontTokens $tokens,
        private readonly CatalogDocument $catalogDocument,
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
        $storeId = (int)$store->getId();
        if (!$this->config->isTokenEndpointEnabled($storeId)) {
            return $this->errorResponse->set($result, 404, "This store view does not hand out Luigi's Box tokens");
        }
        if (!$this->config->isStoreViewSynced($storeId)) {
            return $this->errorResponse->set($result, 404, "This store view is not synced to Luigi's Box");
        }
        $catalogId = $this->config->catalogId($storeId);
        $priceGroup = $this->priceGroups->forCustomerGroup((int)$this->customerSession->getCustomerGroupId());
        $token = $this->tokens->forGroup($catalogId, $priceGroup, $this->errorResponse->requestId());
        if (!isset($token['access_token'])) {
            $result->setHeader('Retry-After', (string)$token['retry_after'], true);

            return $this->errorResponse->set($result, 503, "Luigi's Box gave no token; try again later");
        }

        return $result->setData($token + [
            'token_type' => 'Bearer',
            'catalog_id' => $catalogId,
            'price_group' => (string)$priceGroup,
            // The catalog holds each market's price lists under a field of its own.
            'price_list_field' => $this->catalogDocument->suffixed(
                PriceGroups::FIELD,
                $this->config->marketKey($storeId)
            ),
        ]);
    }
}
