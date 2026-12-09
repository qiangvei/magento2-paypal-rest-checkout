<?php
declare(strict_types=1);

namespace Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Mohan\PaypalRest\Model\PaypalOrderLink as PaypalOrderLinkModel;
use Mohan\PaypalRest\Model\ResourceModel\PaypalOrderLink as PaypalOrderLinkResource;

/**
 * Collection for the link table.
 *
 * The P0 reconciliation path does not use it (it needs a JOIN on sales_order and
 * a LIMIT, see ResourceModel::fetchReconcileBatch); it exists for QA probes and
 * for the future admin grid that ARCH §6 defers to P1.
 */
class Collection extends AbstractCollection
{
    protected function _construct(): void
    {
        $this->_init(PaypalOrderLinkModel::class, PaypalOrderLinkResource::class);
    }
}
