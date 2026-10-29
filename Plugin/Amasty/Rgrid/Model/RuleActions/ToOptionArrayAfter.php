<?php
namespace Zero1\AutoAddFreeProduct\Plugin\Amasty\Rgrid\Model\RuleActions;

use Zero1\AutoAddFreeProduct\Model\RulesApplierPlugin;

class ToOptionArrayAfter
{
    /**
     * Add the "Auto Add Free Product" label to the Rule Type column of the cart price rule grid
     *
     * @param \Amasty\Rgrid\Model\RuleActions $subject
     * @param array $options
     * @return array
     */
    public function afterToOptionArray($subject, $options)
    {
        $options[RulesApplierPlugin::AUTO_ADD_FREE_PRODUCT] = __('Auto Add Free Product');

        return $options;
    }
}
