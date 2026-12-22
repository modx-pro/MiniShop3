<?php

namespace MiniShop3\Processors\Customer;

use MiniShop3\Controllers\Auth\PasswordAuthProvider;
use MiniShop3\MiniShop3;
use MiniShop3\Model\msCustomer;
use MiniShop3\Model\msOrder;
use MODX\Revolution\Processors\Model\UpdateProcessor;
use MODX\Revolution\Validation\modValidator;

class Update extends UpdateProcessor
{
    use CustomerFieldAllowlistTrait;

    public $classKey = msCustomer::class;
    public $objectType = 'msCustomer';
    public $languageTopics = ['minishop3:default'];
    public $beforeSaveEvent = 'msOnBeforeUpdateCustomer';
    public $afterSaveEvent = 'msOnUpdateCustomer';
    public $permission = 'msorder_save';

    /**
     * Пароль покупателя через legacy-процессор: только с правом настроек,
     * только хэшем. Иначе msorder_save позволял записать произвольное
     * значение в password и захватить аккаунт.
     *
     * @return string|bool
     */
    public function beforeSet()
    {
        $password = $this->getProperty('password');

        if ($password !== null && trim((string) $password) !== '') {
            if (!PasswordAuthProvider::canManageCustomerPassword($this->modx)) {
                return $this->modx->lexicon('access_denied');
            }
            $this->setProperty('password', PasswordAuthProvider::hashPassword(trim((string) $password)));
        } else {
            $this->unsetProperty('password');
        }

        return parent::beforeSet();
    }

    /**
     * Ядро отдаёт в ответе сам объект (UpdateProcessor::cleanup() → success('', $this->object)),
     * а modError::process() разворачивает его полным toArray() — вместе с хешем пароля и
     * токеном сессии. Пустой апдейт становился способом прочитать их (#908).
     *
     * @return array|string
     */
    public function cleanup()
    {
        return $this->success('', $this->allowedCustomerFields($this->object->toArray()));
    }
}
