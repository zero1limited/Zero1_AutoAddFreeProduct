<?php
namespace Zero1\AutoAddFreeProduct\Plugin\Magento\Quote\Model\Quote;

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote;
use Zero1\AutoAddFreeProduct\Model\RulesApplierPlugin;

/**
 * Keeps the free product mark (a quote item option holding the rule id) on free items that are added again from
 * their buy request: reorder, admin edit order, and editing the item from the cart.
 *
 * Without the mark the free item would come back as a normal, paid, item, and the rule would add another free one.
 * An item that is marked but no longer given by its rule is removed when the totals are collected, see
 * \Zero1\AutoAddFreeProduct\Plugin\Magento\Quote\Model\Quote\TotalsCollector\ApplyFreeProductChanges
 */
class KeepFreeProductMark
{
    /**
     * Mark the product being added when its buy request comes from a free item, otherwise make sure it is not
     * marked (e.g. left over on a product instance that is used again)
     *
     * @param Quote $subject
     * @param Product $product
     * @param null|float|array|DataObject $request
     * @param null|string $processMode
     * @return null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeAddProduct(Quote $subject, $product, $request = null, $processMode = null)
    {
        if (!$product instanceof Product) {
            return null;
        }

        $ruleId = $this->getRuleIdFromBuyRequest($request);
        if ($ruleId) {
            $product->addCustomOption(RulesApplierPlugin::FREE_PRODUCT_OPTION, (string)$ruleId);
            return null;
        }

        $options = $product->getCustomOptions();
        if (isset($options[RulesApplierPlugin::FREE_PRODUCT_OPTION])) {
            unset($options[RulesApplierPlugin::FREE_PRODUCT_OPTION]);
            $product->setCustomOptions($options);
        }

        return null;
    }

    /**
     * Editing a free item from the cart adds it again from the submitted buy request, keep it marked so it
     * replaces the free item rather than becoming a new paid item
     *
     * @param Quote $subject
     * @param int $itemId
     * @param array|DataObject $buyRequest
     * @param null|array|DataObject $params
     * @return array|null
     */
    public function beforeUpdateItem(Quote $subject, $itemId, $buyRequest, $params = null)
    {
        $item = $subject->getItemById($itemId);
        $option = $item ? $item->getOptionByCode(RulesApplierPlugin::FREE_PRODUCT_OPTION) : null;
        $ruleId = $option ? (int)$option->getValue() : null;

        if (is_array($buyRequest)) {
            unset($buyRequest[RulesApplierPlugin::FREE_PRODUCT_OPTION]);
            if ($ruleId) {
                $buyRequest[RulesApplierPlugin::FREE_PRODUCT_OPTION] = $ruleId;
            }
        } elseif ($buyRequest instanceof DataObject) {
            $buyRequest->unsetData(RulesApplierPlugin::FREE_PRODUCT_OPTION);
            if ($ruleId) {
                $buyRequest->setData(RulesApplierPlugin::FREE_PRODUCT_OPTION, $ruleId);
            }
        }

        return [$itemId, $buyRequest, $params];
    }

    /**
     * @param null|float|array|DataObject $request
     * @return int|null
     */
    private function getRuleIdFromBuyRequest($request)
    {
        if ($request instanceof DataObject) {
            $ruleId = $request->getData(RulesApplierPlugin::FREE_PRODUCT_OPTION);
        } elseif (is_array($request)) {
            $ruleId = $request[RulesApplierPlugin::FREE_PRODUCT_OPTION] ?? null;
        } else {
            return null;
        }

        return is_scalar($ruleId) && (int)$ruleId > 0 ? (int)$ruleId : null;
    }
}
