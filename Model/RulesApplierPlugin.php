<?php

namespace Zero1\AutoAddFreeProduct\Model;

use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\RulesApplier;

/**
 * Class RulesApplier
 * @package Magento\SalesRule\Model\RulesApplierPlugin
 */
class RulesApplierPlugin
{
    const AUTO_ADD_FREE_PRODUCT = 'auto_add_free_product';

    /**
     * Quote item option holding the id of the rule that added the free product
     */
    const FREE_PRODUCT_OPTION = 'zero1_auto_add_free_product_rule_id';

    /**
     * @var \Magento\SalesRule\Model\Utility
     */
    protected $validatorUtility;

    /**
     * @var FreeProductState
     */
    protected $freeProductState;

    /**
     * @var \Magento\Catalog\Model\ProductFactory
     */
    protected $productFactory;

    /**
     * @var \Magento\Catalog\Model\ResourceModel\Product
     */
    protected $productResource;

    /**
     * @var \Magento\Quote\Model\ResourceModel\Quote\Item
     */
    protected $quoteItemResource;

    /**
     * @var \Psr\Log\LoggerInterface
     */
    protected $logger;

    /**
     * @param \Magento\SalesRule\Model\Utility $utility
     * @param FreeProductState $freeProductState
     * @param \Magento\Catalog\Model\ProductFactory $productFactory
     * @param \Magento\Catalog\Model\ResourceModel\Product $productResource
     * @param \Magento\Quote\Model\ResourceModel\Quote\Item $quoteItemResource
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        \Magento\SalesRule\Model\Utility $utility,
        FreeProductState $freeProductState,
        \Magento\Catalog\Model\ProductFactory $productFactory,
        \Magento\Catalog\Model\ResourceModel\Product $productResource,
        \Magento\Quote\Model\ResourceModel\Quote\Item $quoteItemResource,
        \Psr\Log\LoggerInterface $logger
    ) {
        $this->validatorUtility = $utility;
        $this->freeProductState = $freeProductState;
        $this->productFactory = $productFactory;
        $this->productResource = $productResource;
        $this->quoteItemResource = $quoteItemResource;
        $this->logger = $logger;
    }

    /**
     * @param RulesApplier $subject
     * @param \Closure $proceed
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $item
     * @param \Magento\SalesRule\Model\ResourceModel\Rule\Collection $rules
     * @param bool $skipValidation
     * @param array $couponCodes
     * @return array
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundApplyRules(
        RulesApplier $subject,
        \Closure $proceed,
        $item,
        $rules,
        $skipValidation,
        array $couponCodes = []
    ) {
        // Find, process and remove the auto add free product rule from the stack.
        // Free products whose rule no longer applies are removed once all the totals have been collected, by
        // \Zero1\AutoAddFreeProduct\Plugin\Magento\Quote\Model\Quote\TotalsCollector\ApplyFreeProductChanges
        $originalRules = array();
        $appliedRuleIds = array();
        foreach ($rules as $rule) {
            if ($rule->getSimpleAction() !== self::AUTO_ADD_FREE_PRODUCT) {
                $originalRules[] = $rule;
                continue;
            }

            // Force it to apply the rule, otherwise the actions are never met and
            // it would never get applied.
            if (
                $this->canProcessRule($rule, $item->getAddress())
                && $this->addFreeProduct($rule, $item)
            ) {
                // Flag the coupon as used on the address, otherwise the quote coupon code is
                // cleared by TotalsCollector::_validateCouponCode() and reported as not valid
                $subject->maintainAddressCouponCode(
                    $item->getAddress(),
                    $rule,
                    $item->getQuote()->getCouponCode()
                );
                $appliedRuleIds[$rule->getRuleId()] = $rule->getRuleId();
            }
        }

        return $proceed($item, $originalRules, $skipValidation, $couponCodes) + $appliedRuleIds;
    }

    /**
     * Validate the rule against the address, without the free items added by this module.
     *
     * Otherwise the free item could keep its own rule valid, e.g. for a "total items quantity" condition, or a
     * "product found" condition that the free product also matches.
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param Address $address
     * @return bool
     */
    protected function canProcessRule($rule, $address)
    {
        $items = $address->getAllItems();
        $paidItems = [];
        $freeQty = 0;
        foreach ($items as $key => $addressItem) {
            $parentItem = $addressItem->getParentItem();
            if ($this->isFreeQuoteItem($parentItem ?: $addressItem)) {
                if (!$parentItem) {
                    $freeQty += $addressItem->getQty();
                }
                continue;
            }
            $paidItems[$key] = $addressItem;
        }

        if (count($paidItems) === count($items)) {
            return $this->validatorUtility->canProcessRule($rule, $address);
        }

        // Cache key used by \Magento\Quote\Model\Quote\Address::getAllItems()
        $totalQty = $address->getTotalQty();
        $address->setData('cached_items_all', $paidItems);
        $address->setTotalQty($totalQty - $freeQty);
        try {
            return $this->validatorUtility->canProcessRule($rule, $address);
        } finally {
            $address->setData('cached_items_all', $items);
            $address->setTotalQty($totalQty);
        }
    }

    /**
     * Add the rule's free product to the quote, or bring the free product already added by the rule up to date
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $item
     * @return bool Whether the rule was applied
     */
    public function addFreeProduct($rule, $item)
    {
        $freeItemId = $this->getFreeProductId($rule);
        if (!$freeItemId) {
            return false; // Invalid rule, or the free product does not exist
        }

        /** @var \Magento\Quote\Model\Quote $quote */
        $quote = $item->getQuote();

        if (!$quote) {
            return false;
        }
        // The quote may not be saved yet, e.g. the first product added in a new session: Checkout\Model\Cart::save()
        // collects the totals before saving the quote. The free item is then saved along with the quote.

        $freeItemQty = $this->getFreeItemQty($rule, $quote);
        if (!$freeItemQty) {
            return false; // Paid product is not in the cart
        }

        $quoteItem = $this->getFreeQuoteItem($quote, $rule, $freeItemId);
        if ($quoteItem) {
            $this->updateFreeQuoteItem($quoteItem, $freeItemQty);
        } else {
            $quoteItem = $this->addFreeQuoteItem($quote, $rule, $freeItemId, $freeItemQty);
            if (!$quoteItem) {
                return false; // The free product could not be added
            }
        }

        $this->freeProductState->addKeptItem($quoteItem);

        return true;
    }

    /**
     * Is this quote item a free product added by this module?
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $quoteItem
     * @return bool
     */
    public function isFreeQuoteItem($quoteItem)
    {
        return $this->getFreeQuoteItemRuleId($quoteItem) !== null;
    }

    /**
     * Get the id of the rule that added this free quote item, or null if it is not a free item added by this module
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $quoteItem
     * @return int|null
     */
    public function getFreeQuoteItemRuleId($quoteItem)
    {
        $option = $quoteItem->getOptionByCode(self::FREE_PRODUCT_OPTION);

        return $option ? (int)$option->getValue() : null;
    }

    /**
     * Get the id of the free product from the rule actions
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @return int|null
     */
    protected function getFreeProductId($rule)
    {
        $actions = $rule->getActions()->asArray();
        if (!$actions) {
            return null; // Invalid rule
        }

        if (!isset($actions['type']) || $actions['type'] !== 'Magento\SalesRule\Model\Rule\Condition\Product\Combine') {
            return null; // Invalid rule type
        }

        if (!isset($actions['conditions']) || count($actions['conditions']) !== 1) {
            return null; // Invalid rule condition
        }

        // Is this a product combination rule?
        $condition = $actions['conditions'][0];
        if (
            $condition['type'] !== 'Magento\SalesRule\Model\Rule\Condition\Product'
            || !isset($condition['value'])
            || is_array($condition['value'])
        ) {
            return null;
        }

        $freeItemId = $this->productResource->getIdBySku($condition['value']);

        return $freeItemId ? (int)$freeItemId : null;
    }

    /**
     * Work out how many free items the rule gives.
     *
     * "Buy 1 get this free" rules (see README: the conditions are a single "product found" / "product
     * subselect" with a single product condition) give one free item per paid item in the cart.
     *
     * Any other conditions (e.g. "Subtotal greater than", or a coupon code with no product condition) have
     * already been validated against the quote by Utility::canProcessRule() before this is called, so the
     * rule gives a single free item.
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param \Magento\Quote\Model\Quote $quote
     * @return float
     */
    protected function getFreeItemQty($rule, $quote)
    {
        $paidItemSku = $this->getPaidItemSku($rule);
        if ($paidItemSku === null) {
            return 1;
        }

        $paidItemId = $this->productResource->getIdBySku($paidItemSku);
        if (!$paidItemId) {
            return 1;
        }

        $paidItemQty = 0;
        foreach ($quote->getAllItems() as $quoteItem) {
            if ($quoteItem->getProductId() == $paidItemId && !$this->isFreeQuoteItem($quoteItem)) {
                $paidItemQty += $quoteItem->getTotalQty();
            }
        }

        return $paidItemQty;
    }

    /**
     * Get the SKU of the paid product from a "Buy 1 get this free" rule, or null for any other conditions.
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @return string|null
     */
    protected function getPaidItemSku($rule)
    {
        $conditions = $rule->getConditions()->asArray();

        if (!isset($conditions['type']) || $conditions['type'] !== 'Magento\SalesRule\Model\Rule\Condition\Combine') {
            return null;
        }

        if (!isset($conditions['conditions']) || count($conditions['conditions']) !== 1) {
            return null;
        }

        // Is this a product combination rule?
        $condition = $conditions['conditions'][0];
        if (!in_array($condition['type'], [
            'Magento\SalesRule\Model\Rule\Condition\Product\Found',
            'Magento\SalesRule\Model\Rule\Condition\Product\Subselect',
        ], true)) {
            return null;
        }

        // "If an item is NOT FOUND..."
        if ($condition['type'] === 'Magento\SalesRule\Model\Rule\Condition\Product\Found' && empty($condition['value'])) {
            return null;
        }

        if (!isset($condition['conditions']) || count($condition['conditions']) !== 1) {
            return null;
        }

        $condition = $condition['conditions'][0];
        if (
            $condition['type'] !== 'Magento\SalesRule\Model\Rule\Condition\Product'
            || ($condition['attribute'] ?? null) !== 'sku'
            || ($condition['operator'] ?? null) !== '=='
            || !isset($condition['value'])
            || is_array($condition['value'])
        ) {
            return null;
        }

        return (string)$condition['value'];
    }

    /**
     * Find the free quote item previously added by the rule
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param int $freeItemId
     * @return \Magento\Quote\Model\Quote\Item|null
     */
    protected function getFreeQuoteItem($quote, $rule, $freeItemId)
    {
        foreach ($quote->getAllVisibleItems() as $quoteItem) {
            if (
                $quoteItem->getProductId() == $freeItemId
                && $this->getFreeQuoteItemRuleId($quoteItem) === (int)$rule->getRuleId()
            ) {
                return $quoteItem;
            }
        }

        return null;
    }

    /**
     * Add the free product to the quote as a new, free, quote item
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param int $freeItemId
     * @param float $qty
     * @return \Magento\Quote\Model\Quote\Item|null
     */
    protected function addFreeQuoteItem($quote, $rule, $freeItemId, $qty)
    {
        $quoteItem = null;
        try {
            /** @var \Magento\Catalog\Model\Product $freeProduct */
            $freeProduct = $this->productFactory->create();
            $freeProduct->setStoreId($quote->getStoreId())->load($freeItemId);

            // Mark the item, so it is kept apart from the same product added to the cart by the customer and can be
            // removed again when the rule no longer applies. The rule id is also kept in the buy request, so the
            // mark is restored when the item is added again from it (reorder, edit order, cart item edit), see
            // \Zero1\AutoAddFreeProduct\Plugin\Magento\Quote\Model\Quote\KeepFreeProductMark
            $freeProduct->addCustomOption(self::FREE_PRODUCT_OPTION, (string)(int)$rule->getRuleId());

            $quoteItem = $quote->addProduct($freeProduct, new \Magento\Framework\DataObject([
                'qty' => $qty,
                self::FREE_PRODUCT_OPTION => (int)$rule->getRuleId(),
            ]));

            // addProduct() returns an error string when the product cannot be added
            if (!$quoteItem instanceof \Magento\Quote\Model\Quote\Item) {
                $this->logger->warning(sprintf(
                    'Zero1_AutoAddFreeProduct: rule %s could not add free product %s: %s',
                    $rule->getRuleId(),
                    $freeItemId,
                    (string)$quoteItem
                ));
                return null;
            }

            $quoteItem->setCustomPrice(0);
            $quoteItem->setOriginalCustomPrice(0);
            $quoteItem->setQty($qty);
            if ($quote->getId()) {
                $quoteItem->save();
            }
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Zero1_AutoAddFreeProduct: rule %s could not add free product %s: %s',
                $rule->getRuleId(),
                $freeItemId,
                $e->getMessage()
            ), ['exception' => $e]);
            if ($quoteItem instanceof \Magento\Quote\Model\Quote\Item && !$quoteItem->getId()) {
                $quote->deleteItem($quoteItem);
            }
            return null;
        }

        $this->freeProductState->setChanged();

        return $quoteItem;
    }

    /**
     * Make sure the free quote item is still free and has the right qty
     *
     * @param \Magento\Quote\Model\Quote\Item $quoteItem
     * @param float $qty
     * @return void
     */
    protected function updateFreeQuoteItem($quoteItem, $qty)
    {
        if (!$this->hasZeroCustomPrice($quoteItem)) {
            $quoteItem->setCustomPrice(0);
            $quoteItem->setOriginalCustomPrice(0);
            // The tax totals keep the price they calculated with on the item, and only work it out again when it is
            // empty, so clear it for the totals to be collected again with the free price
            $quoteItem->setTaxCalculationPrice(null);
            $quoteItem->setBaseTaxCalculationPrice(null);
            if ($quoteItem->getId()) {
                // Quote items are only saved when the resource model's snapshot reports them as changed, and it
                // compares with "!=", where null == 0, so save() would skip changing "no custom price" to 0
                $this->quoteItemResource->getConnection()->update(
                    $this->quoteItemResource->getMainTable(),
                    ['custom_price' => 0, 'original_custom_price' => 0],
                    ['item_id = ?' => (int)$quoteItem->getId()]
                );
            }
            $this->freeProductState->setChanged();
        }

        if ((float)$quoteItem->getQty() !== (float)$qty) {
            $quoteItem->setQty($qty);
            if ($quoteItem->getQuote() && $quoteItem->getQuote()->getId()) {
                $quoteItem->save();
            }
            $this->freeProductState->setChanged();
        }
    }

    /**
     * @param \Magento\Quote\Model\Quote\Item $quoteItem
     * @return bool
     */
    protected function hasZeroCustomPrice($quoteItem)
    {
        foreach ([$quoteItem->getCustomPrice(), $quoteItem->getOriginalCustomPrice()] as $price) {
            if ($price === null || $price === '' || (float)$price !== 0.0) {
                return false;
            }
        }

        return true;
    }
}
