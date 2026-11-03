<?php
namespace Zero1\AutoAddFreeProduct\Plugin\Magento\SalesRule\Model\Validator;

use Magento\SalesRule\Model\Validator;
use Zero1\AutoAddFreeProduct\Model\RulesApplierPlugin;

/**
 * Auto add free product rules give no shipping discount, keep them out of the shipping discount.
 *
 * Otherwise a rule with "Apply to Shipping Amount" set would keep its coupon code applied through
 * Validator::processShippingAmount() even when the free product could not be added.
 */
class ExcludeFromShippingDiscount
{
    /**
     * @param Validator $subject
     * @param \Magento\SalesRule\Model\ResourceModel\Rule\Collection|\Magento\SalesRule\Model\Rule[] $rules
     * @return \Magento\SalesRule\Model\ResourceModel\Rule\Collection|\Magento\SalesRule\Model\Rule[]
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetRules(Validator $subject, $rules)
    {
        foreach ($rules as $rule) {
            if ($rule->getSimpleAction() === RulesApplierPlugin::AUTO_ADD_FREE_PRODUCT && $rule->getApplyToShipping()) {
                $rule->setApplyToShipping(0);
            }
        }

        return $rules;
    }
}
