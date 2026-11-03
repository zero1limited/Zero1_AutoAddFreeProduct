<?php
namespace Zero1\AutoAddFreeProduct\Plugin\Magento\Quote\Model\Quote\TotalsCollector;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\TotalsCollector;
use Zero1\AutoAddFreeProduct\Model\FreeProductState;
use Zero1\AutoAddFreeProduct\Model\RulesApplierPlugin;

/**
 * Removes free products whose rule no longer applies (e.g. the coupon code was removed or replaced, or the paid
 * product was removed), and collects the totals again when the free products have changed.
 *
 * The free products are added while the discount totals are collected, which is after the subtotals have been
 * collected, so without collecting again the new free item would be missing from the totals until the next time
 * they are collected.
 */
class ApplyFreeProductChanges
{
    /**
     * @var FreeProductState
     */
    private $freeProductState;

    /**
     * @var \Magento\Quote\Model\ResourceModel\Quote\Item
     */
    private $quoteItemResource;

    /**
     * @var bool
     */
    private $isCollecting = false;

    /**
     * @param FreeProductState $freeProductState
     * @param \Magento\Quote\Model\ResourceModel\Quote\Item $quoteItemResource
     */
    public function __construct(
        FreeProductState $freeProductState,
        \Magento\Quote\Model\ResourceModel\Quote\Item $quoteItemResource
    ) {
        $this->freeProductState = $freeProductState;
        $this->quoteItemResource = $quoteItemResource;
    }

    /**
     * @param TotalsCollector $subject
     * @param callable $proceed
     * @param Quote $quote
     * @return Quote\Address\Total
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundCollect(TotalsCollector $subject, callable $proceed, Quote $quote)
    {
        if ($this->isCollecting) {
            // Nested collection, the outer collection takes care of the free products
            return $proceed($quote);
        }

        $this->isCollecting = true;
        try {
            $this->freeProductState->start();
            $total = $proceed($quote);
            $this->removeFreeProductsNoLongerApplied($quote);

            if ($this->freeProductState->isChanged()) {
                $this->resetAddressItems($quote);
                $this->freeProductState->start();
                $total = $proceed($quote);
                // Only remove, there is no further collection, a free item has no effect on the totals
                $this->removeFreeProductsNoLongerApplied($quote);
            }
        } finally {
            $this->isCollecting = false;
        }

        return $total;
    }

    /**
     * Remove the free items added by rules that were not applied by this totals collection
     *
     * @param Quote $quote
     * @return void
     */
    private function removeFreeProductsNoLongerApplied(Quote $quote)
    {
        foreach ($quote->getAllVisibleItems() as $quoteItem) {
            if (!$quoteItem->getOptionByCode(RulesApplierPlugin::FREE_PRODUCT_OPTION)
                || $this->freeProductState->isItemKept($quoteItem)
            ) {
                continue;
            }

            if ($quoteItem->getId()) {
                $quote->removeItem($quoteItem->getId());
                // Free items are saved as soon as they are added, so delete them straight away too
                $this->quoteItemResource->delete($quoteItem);
            } else {
                // Not saved yet, e.g. cloned by Quote::merge(). Quote::removeItem(null) would remove the first
                // unsaved item instead, so remove this one from the items collection directly
                $quoteItem->isDeleted(true);
                $items = $quote->getItemsCollection();
                foreach ($items->getItems() as $key => $item) {
                    if ($item === $quoteItem) {
                        $items->removeItemByKey($key);
                    }
                }
            }
            $this->freeProductState->setChanged();
        }
    }

    /**
     * Make the addresses pick up the added/removed free items when the totals are collected again
     *
     * @param Quote $quote
     * @return void
     */
    private function resetAddressItems(Quote $quote)
    {
        foreach ($quote->getAllAddresses() as $address) {
            // Cache key used by \Magento\Quote\Model\Quote\Address::getAllItems()
            $address->unsetData('cached_items_all');
        }
    }
}
