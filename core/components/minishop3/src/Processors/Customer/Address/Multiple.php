<?php

namespace MiniShop3\Processors\Customer\Address;

use MODX\Revolution\Processors\ModelProcessor;

class Multiple extends ModelProcessor
{
    // Bulk operations dispatch to Update/Remove processors that gate themselves;
    // the entry point must not be reachable by mgr-auth alone (#895).
    public $permission = 'mscustomer_save';

    /**
     * @return array|string
     */
    public function process()
    {
        $method = $this->getProperty('method', false);
        if (!$method) {
            return $this->failure();
        }
        $method = ucfirst($method);
        $ids = json_decode($this->getProperty('ids'), true);
        if (empty($ids)) {
            return $this->success();
        }

        foreach ($ids as $id) {
            $this->modx->error->reset();
            $this->modx->runProcessor('MiniShop3\\Processors\\Customer\\Address\\' . $method, [
                'id' => $id,
            ]);
        }

        return $this->success();
    }
}
