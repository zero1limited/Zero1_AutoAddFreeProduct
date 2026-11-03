<?php
namespace Zero1\AutoAddFreeProduct\Model;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * Tracks the auto added free products during the current quote totals collection.
 *
 * Shared between RulesApplierPlugin (which adds the free products while the discount totals are collected) and
 * the TotalsCollector plugin (which removes free products whose rule no longer applies, then recollects the totals).
 */
class FreeProductState implements ResetAfterRequestInterface
{
    /**
     * @var true[] Free quote items whose rule was applied, keyed by object id (items cloned by a quote merge have
     *             no item id yet)
     */
    private $keptItems = [];

    /**
     * @var bool Whether a free quote item was added, removed or updated
     */
    private $changed = false;

    /**
     * Start tracking a new totals collection
     *
     * @return void
     */
    public function start()
    {
        $this->keptItems = [];
        $this->changed = false;
    }

    /**
     * Flag a free quote item as still given by its rule
     *
     * @param \Magento\Quote\Model\Quote\Item $quoteItem
     * @return void
     */
    public function addKeptItem($quoteItem)
    {
        $this->keptItems[spl_object_id($quoteItem)] = true;
    }

    /**
     * @param \Magento\Quote\Model\Quote\Item $quoteItem
     * @return bool
     */
    public function isItemKept($quoteItem)
    {
        return isset($this->keptItems[spl_object_id($quoteItem)]);
    }

    /**
     * @return void
     */
    public function setChanged()
    {
        $this->changed = true;
    }

    /**
     * @return bool
     */
    public function isChanged()
    {
        return $this->changed;
    }

    /**
     * @inheritDoc
     */
    public function _resetState(): void
    {
        $this->start();
    }
}
