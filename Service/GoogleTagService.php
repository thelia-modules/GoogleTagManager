<?php

namespace GoogleTagManager\Service;

use GoogleTagManager\Events\GoogleTagItemEvent;
use GoogleTagManager\Events\GoogleTagPageViewEvent;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Taxation\TaxEngine\Calculator;
use Thelia\Domain\Taxation\TaxEngine\TaxEngine;
use Thelia\Model\BrandQuery;
use Thelia\Model\CartItem;
use Thelia\Model\CartQuery;
use Thelia\Model\Category;
use Thelia\Model\CategoryQuery;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Customer;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;

class GoogleTagService
{
    public function __construct(
        protected RequestStack $requestStack,
        protected TaxEngine $taxEngine,
        protected EventDispatcherInterface $dispatcher
    ) {
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getTheliaPageViewParameters(): false|string
    {
        /** @var Customer $user */
        $user = $this->requestStack->getSession()->getCustomerUser();
        $isConnected = null !== $user ? 1 : 0;

        $currentRequest = $this->requestStack->getCurrentRequest();
        $view = $currentRequest?->attributes->get('_view', $currentRequest->query->get('_view', $currentRequest->request->get('_view')));
        $pageType = $this->getPageType($view);

        $result = [
            'event' => 'thelia_page_view',
            'user' => [
                'logged' => $isConnected
            ],
            'google_tag_params' => [
                'ecomm_pagetype' => $this->getPageType($view)
            ]
        ];

        if ($isConnected) {
            $result['user']['userId'] = $user->getRef();
            $result['user']['umd'] = hash('md5', $user->getEmail());
            $result['user']['ush'] = hash('sha256', $user->getEmail());
        }

        if (in_array($pageType, ['category', 'product'])) {
            $result['google_tag_params']['ecomm_category'] = $this->getPageName($view);
        }

        if ($pageType === 'product') {
            $result['google_tag_params']['ecomm_prodid'] = $this->getPageProductRef($view);
        }

        if (in_array($pageType, ['cart', 'purchase'])) {
            $result['google_tag_params']['ecomm_totalvalue'] = $this->getOrderTotalAmount($view);
        }

        $event = new GoogleTagPageViewEvent($result, $user, $view);
        $event = $this->dispatcher->dispatch($event);
        return json_encode($event->getResult(), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     */
    public function getProductItem(
        Product              $product,
        Lang                 $lang,
        Currency             $currency,
        ?ProductSaleElements $pse = null,
                             $quantity = null,
                             $itemList = false,
                             $taxed = false,
        ?Country             $country = null
    ): array {
        $product->setLocale($lang->getLocale());
        $isDefaultPse = false;

        $category = CategoryQuery::create()->findPk($product->getDefaultCategoryId());
        $categories = $this->getCategories($category, $lang->getLocale(), []);

        if (null === $pse) {
            $isDefaultPse = true;
            $pse = $product->getDefaultSaleElements();
        }

        $productPrice = $pse->getPromo() ?
            $pse->getPricesByCurrency($currency)->getPromoPrice() :
            $pse->getPricesByCurrency($currency)->getPrice();

        if ($taxed && null !== $country) {
            $calculator = new Calculator();
            $calculator->loadTaxRule($product->getTaxRule(), $country, $product);
            $productPrice = $calculator->getTaxedPrice($productPrice);
        }

        if (null === $quantity) {
            $quantity = (int)$pse->getQuantity();
        }

        $brand = $product->getBrand();

        $item = [
            'item_id' => (string)$product->getId(),
            'item_name' => htmlspecialchars($product->getTitle()),
            'item_brand' => htmlspecialchars(null !== $brand ? $brand->setLocale($lang->getLocale())->getTitle() : ConfigQuery::read('store_name')),
            'affiliation' => htmlspecialchars(ConfigQuery::read('store_name')),
            'price' => round($productPrice, 2),
            'currency' => $currency->getCode(),
            'quantity' => $quantity
        ];

        if ($itemList) {
            $currentRequest = $this->requestStack->getCurrentRequest();
            $listView = $currentRequest?->attributes->get('_view', $currentRequest->query->get('_view', $currentRequest->request->get('_view')));
            $item['item_list_id'] = $listView;
            $item['item_list_name'] = $listView;
        }

        foreach ($categories as $index => $categoryTitle) {
            $categoryIndex = 'item_category' . $index + 1;
            if ($index === 0) {
                $categoryIndex = 'item_category';
            }
            $item[$categoryIndex] = htmlspecialchars($categoryTitle);
        }

        if (!$isDefaultPse) {
            $attributes = '';
            foreach ($combinations = $pse->getAttributeCombinations() as $combinationIndex => $attributeCombination) {
                $attribute = $attributeCombination->getAttribute()->setLocale($lang->getLocale());
                $attributeAv = $attributeCombination->getAttributeAv()->setLocale($lang->getLocale());
                $attributes .= htmlspecialchars($attribute->getTitle() . ': ' . $attributeAv->getTitle());

                if ($combinationIndex + 1 !== count($combinations->getData())) {
                    $attributes .= ', ';
                }
            }

            if (!empty($attributes)) {
                $item['item_variant'] = $attributes;
            }
        }

        return $this->dispatchItem($item, $product, null, $lang->getLocale());
    }

    /**
     * @throws PropelException
     */
    public function getOrderProductItem(
        OrderProduct         $orderProduct,
        Lang                 $lang,
        Currency             $currency,
        $quantity = null,
        $itemList = false,
        $taxed = false,
        ?Country             $country = null
    ): array {
        $product = ProductQuery::create()->findOneByRef($orderProduct->getProductRef());
        $brand = $product?->getBrand();

        $category = CategoryQuery::create()->findPk($product?->getDefaultCategoryId());
        $categories = $category ? $this->getCategories($category, $lang->getLocale(), []) : [];

        // The unit price has to multiply back to the amount the line was invoiced,
        // otherwise the items of a purchase do not add up to the value of the event.
        // See OrderLineAmount: every tax of the line counts, and the line is totalled
        // with the rounding rule its order was invoiced with.
        $reportedQuantity = (float) ($quantity ?? $orderProduct->getQuantity());
        $productPrice = OrderLineAmount::unitAmount($orderProduct, $taxed && null !== $country, $reportedQuantity);

        $item = [
            'item_id' => (string)($product?->getId() ?? $orderProduct->getProductRef()),
            'item_name' => htmlspecialchars($orderProduct->getTitle()),
            'item_brand' => htmlspecialchars(null !== $brand ? $brand->setLocale($lang->getLocale())->getTitle() : ConfigQuery::read('store_name')),
            'affiliation' => htmlspecialchars(ConfigQuery::read('store_name')),
            'price' => $productPrice,
            'currency' => $currency->getCode(),
            'quantity' => $quantity
        ];

        if ($itemList) {
            $currentRequest = $this->requestStack->getCurrentRequest();
            $listView = $currentRequest?->attributes->get('_view', $currentRequest->query->get('_view', $currentRequest->request->get('_view')));
            $item['item_list_id'] = $listView;
            $item['item_list_name'] = $listView;
        }

        foreach ($categories as $index => $categoryTitle) {
            $categoryIndex = 'item_category' . $index + 1;
            if ($index === 0) {
                $categoryIndex = 'item_category';
            }
            $item[$categoryIndex] = htmlspecialchars($categoryTitle);
        }

        $attributes = '';
        foreach ($combinations = $orderProduct->getOrderProductAttributeCombinations() as $combinationIndex => $attributeCombination) {
            $attributes .= htmlspecialchars($attributeCombination->getAttributeTitle() . ': ' . $attributeCombination->getAttributeAvTitle());

            if ($combinationIndex + 1 !== count($combinations->getData())) {
                $attributes .= ', ';
            }
        }

        if (!empty($attributes)) {
            $item['item_variant'] = $attributes;
        }

        return $this->dispatchItem($item, $product, $orderProduct, $lang->getLocale());
    }

    /**
     * @throws PropelException
     */
    public function getProductItems(?array $productIds = null, $itemList = false): array
    {
        $session = $this->requestStack->getSession();
        $products = ProductQuery::create()->filterById($productIds)->find();

        /** @var Lang $lang */
        $lang = $session->get('thelia.current.lang') ?: LangQuery::create()->filterByByDefault(1)->findOne();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $items = [];

        foreach ($products as $product) {
            $items[] = $this->getProductItem($product, $lang, $currency, null, null, $itemList);
        }

        return $items;
    }

    /**
     * @throws \JsonException
     */
    public function getLogInData($authAction): false|string
    {
        /** @var Customer $customer */
        $customer = $this->requestStack->getSession()->getCustomerUser();
        $isConnected = null !== $customer ? 1 : 0;

        $result = [
            'event' => 'thelia_auth_success',
            'auth_action' => $authAction,
            'user' => [
                'logged' => $isConnected
            ]
        ];

        if ($isConnected) {
            $result['user']['userId'] = $customer->getRef();
        }

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getCartData(?int $cartId, $addressCountry): string
    {
        if (!$cartId || !$cart = CartQuery::create()->findPk($cartId)) {
            return json_encode([], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        }

        $items = array_map(function (CartItem $cartItem) use ($addressCountry) {
            return $this->getProductCartItems($cartItem, $addressCountry);
        }, iterator_to_array($cart->getCartItems()));

        return json_encode([
            'event' => 'view_cart',
            'ecommerce' => [
                'currency' => $cart->getCurrency()?->getCode(),
                'value' => self::amount($cart->getTotalAmount(true, $addressCountry)),
                'items' => $items
            ]
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getCheckOutData(?int $cartId, Country $addressCountry, ?string $eventName = 'begin_checkout'): string
    {
        if (!$cartId || !$cart = CartQuery::create()->findPk($cartId)) {
            return json_encode([], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        }

        /** @var Session $session */
        $session = $this->requestStack->getSession();

        $coupons = implode(',', $session->getConsumedCoupons());

        $items = array_map(function (CartItem $cartItem) use ($addressCountry) {
            return $this->getProductCartItems($cartItem, $addressCountry);
        }, iterator_to_array($cart->getCartItems()));

        return json_encode([
            'event' => $eventName,
            'ecommerce' => [
                'currency' => $cart->getCurrency()?->getCode(),
                'value' => self::amount($cart->getTotalAmount(true, $addressCountry)),
                'coupon' => $coupons,
                'items' => $items
            ]
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getPaymentInfo(int $orderId): false|string|null
    {
        $tax = 0;
        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order) {
            return null;
        }

        /** @var Session $session */
        $session = $this->requestStack->getSession();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $coupons = implode(',', $session->getConsumedCoupons());

        $paymentType = $order->getPaymentModuleInstance()->getCode();
        $value = self::amount($order->getTotalAmount($tax, false) - $tax);

        return json_encode([
            'event' => 'add_payment_info',
            'ecommerce' => [
                'currency' => $currency?->getCode(),
                'value' => $value,
                'coupon' => $coupons,
                'payment_type' => $paymentType,
                'items' => $this->getOrderProductItems($order, $order->getOrderAddressRelatedByInvoiceOrderAddressId()->getCountry())
            ]
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getShippingInfo(int $orderId): false|string|null
    {
        $tax = 0;
        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order) {
            return null;
        }

        /** @var Session $session */
        $session = $this->requestStack->getSession();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $coupons = implode(',', $session->getConsumedCoupons());

        $shippingType = $order->getDeliveryModuleInstance()->getCode();
        $value = self::amount($order->getTotalAmount($tax, false) - $tax);

        return json_encode([
            'event' => 'add_shipping_info',
            'ecommerce' => [
                'currency' => $currency?->getCode(),
                'value' => $value,
                'coupon' => $coupons,
                'shipping_tier' => $shippingType,
                'items' => $this->getOrderProductItems($order, $order->getOrderAddressRelatedByInvoiceOrderAddressId()->getCountry())
            ]
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     * @throws \JsonException
     */
    public function getPurchaseData(int $orderId): false|string|null
    {
        $tax = 0;
        $order = OrderQuery::create()->findPk($orderId);

        if (null === $order) {
            return null;
        }

        /** @var Session $session */
        $session = $this->requestStack->getSession();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $invoiceAddress = $order->getOrderAddressRelatedByInvoiceOrderAddressId();
        $address = $invoiceAddress->getAddress1() .
            (empty($invoiceAddress->getAddress2()) ? '' : ' ' . $invoiceAddress->getAddress2()) .
            (empty($invoiceAddress->getAddress3()) ? '' : ' ' . $invoiceAddress->getAddress3());

        // The value is the order before tax and before postage; $tax is filled by this call.
        $value = self::amount($order->getTotalAmount($tax, false) - $tax);

        return json_encode([
            'event' => 'purchase',
            'ecommerce' => [
                'transaction_id' => $order->getRef(),
                'value' => $value,
                // value, tax and shipping are on one basis: value + shipping + tax is what the customer paid
                'tax' => self::amount($tax + (float) $order->getPostageTax()),
                'shipping' => self::amount($order->getUntaxedPostage()),
                'currency' => $currency?->getCode(),
                'affiliation' => htmlspecialchars(ConfigQuery::read('store_name')),
                'items' => $this->getOrderProductItems($order, $invoiceAddress->getCountry())
            ],
            'user_purchase' => [
                'email' => $order->getCustomer()->getEmail(),
                'address' => [
                    'first_name' => $invoiceAddress->getFirstname(),
                    'last_name' => $invoiceAddress->getLastname(),
                    'address' => $address,
                    'city' => $invoiceAddress->getZipcode(),
                    'country' => $invoiceAddress->getCountry()->getIsoalpha2()
                ]
            ]
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
    }

    /**
     * @throws PropelException
     */
    public function getOrderProductItems(Order $order, Country $country): array
    {
        $session = $this->requestStack->getSession();
        $products = $order->getOrderProducts();

        /** @var Lang $lang */
        $lang = $session->get('thelia.current.lang') ?: LangQuery::create()->filterByByDefault(1)->findOne();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $items = [];

        // Items report the unit price before tax, and so does the event value (GA4: the sum of price times quantity).
        foreach ($products as $orderProduct) {
            $items[] = $this->getOrderProductItem($orderProduct, $lang, $currency, $orderProduct->getQuantity(), false, false, $country);
        }

        return $items;
    }

    /**
     * @throws PropelException
     */
    public function getProductCartItems(CartItem $cartItem, Country $country): array
    {
        $session = $this->requestStack->getSession();

        /** @var Lang $lang */
        $lang = $session->get('thelia.current.lang') ?: LangQuery::create()->filterByByDefault(1)->findOne();

        $currency = $session->getCurrency() ?: CurrencyQuery::create()->findOneByByDefault(1);

        $product = $cartItem->getProductSaleElements()->getProduct();

        // Items report the unit price before tax, and so does the event value (GA4: the sum of price times quantity).
        return $this->getProductItem($product, $lang, $currency, $cartItem->getProductSaleElements(), $cartItem->getQuantity(), false, false, $country);
    }

    protected function dispatchItem(array $item, ?Product $product, ?OrderProduct $orderProduct, string $locale): array
    {
        return $this->dispatcher->dispatch(new GoogleTagItemEvent($item, $product, $orderProduct, $locale))->getItem();
    }

    /**
     * A monetary amount of an event (value, tax, shipping), rounded to the cent: the core
     * sums amounts as floats, which leaves a tail of decimals (11.950000000000001), and
     * reads the postage as the raw DECIMAL string ("0.000000").
     */
    protected static function amount(float|int|string|null $amount): float
    {
        return round((float) $amount, 2);
    }

    protected function getCategories(Category $category, $locale, $categories)
    {
        if ($category->getParent() !== 0) {
            $parent = CategoryQuery::create()->findPk($category->getParent());
            $categories = $this->getCategories($parent, $locale, $categories);
        }

        $categories[] = htmlspecialchars($category->setLocale($locale)->getTitle());

        return $categories;
    }

    protected function getPageType($view): string
    {
        return match ($view) {
            'index' => 'home',
            'product', 'category', 'content' => $view,
            'brand' => 'category',
            'folder' => 'dossier',
            'search' => 'searchresults',
            'cart', 'order-delivery' => 'cart',
            'order-placed' => 'purchase',
            'account', 'account-orders', 'account-update', 'account-address' => 'account',
            default => 'other',
        };
    }

    protected function getPageName($view): ?string
    {
        $currentRequest = $this->requestStack->getCurrentRequest();
        switch ($view) {
            case 'category':
                $pageEntity = CategoryQuery::create()->findPk($currentRequest?->attributes->get('category_id', $currentRequest->query->get('category_id', $currentRequest->request->get('category_id'))));
                break;
            case 'brand':
                $pageEntity = BrandQuery::create()->findPk($currentRequest?->attributes->get('brand_id', $currentRequest->query->get('brand_id', $currentRequest->request->get('brand_id'))));
                break;
            case 'product':
                $pageEntity = ProductQuery::create()->findPk($currentRequest?->attributes->get('product_id', $currentRequest->query->get('product_id', $currentRequest->request->get('product_id'))));
                break;
            default:
                return null;
        }

        if (null === $pageEntity) {
            return null;
        }

        $lang = $this->requestStack->getSession()->getLang();
        if (null === $lang) {
            return null;
        }

        return htmlspecialchars($pageEntity->setLocale($lang->getLocale())->getTitle());
    }

    /**
     * @throws PropelException
     */
    protected function getPageProductRef($view)
    {
        $currentRequest = $this->requestStack->getCurrentRequest();
        switch ($view) {
            case 'product':
                $product = ProductQuery::create()->findPk($currentRequest->attributes->get('product_id', $currentRequest->query->get('product_id', $currentRequest->request->get('product_id'))));
                $productRefs = [$product->getRef()];
                break;

            case 'cart':
            case 'order-delivery':
                $cart = $this->requestStack->getSession()->getSessionCart();
                $productRefs = array_map(static function (CartItem $item) {
                    return $item->getProduct()->getRef();
                }, iterator_to_array($cart?->getCartItems()));
                break;

            case 'order-placed':
                $order = OrderQuery::create()->findPk($currentRequest?->attributes->get('order_id', $currentRequest->query->get('order_id', $currentRequest->request->get('order_id'))));
                $productRefs = array_map(static function (OrderProduct $item) {
                    return $item->getProductRef();
                }, iterator_to_array($order->getOrderProducts()));
                break;

            default:
                return null;
        }

        return $productRefs;
    }

    /**
     * @throws PropelException
     */
    protected function getOrderTotalAmount($view)
    {
        $tax = 0;

        switch ($view) {
            case 'cart':
            case 'order-delivery':
                $cart = $this->requestStack->getSession()->getSessionCart($this->dispatcher);
                return null === $cart ? null : self::amount($cart->getTaxedAmount($this->taxEngine->getDeliveryCountry()));
            case 'order-placed':
                $currentRequest = $this->requestStack->getCurrentRequest();
                $order = OrderQuery::create()->findPk($currentRequest?->attributes->get('order_id', $currentRequest->query->get('order_id', $currentRequest->request->get('order_id'))));
                return self::amount($order->getTotalAmount($tax, false) - $tax);
            default:
                return null;
        }
    }
}
