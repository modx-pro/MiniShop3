<?php

namespace MiniShop3\Processors\Customer;

use MiniShop3\Model\msCustomer;
use MiniShop3\Services\Customer\CustomerManagerFields;
use MiniShop3\Services\Grid\SortParamPolicy;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOQuery;
use xPDO\Om\xPDOQueryCondition;

class GetList extends GetListProcessor
{
    use CustomerFieldAllowlistTrait;

    public $classKey = msCustomer::class;
    public $languageTopics = ['default', 'minishop3:manager'];
    public $defaultSortField = 'id';
    public $defaultSortDirection = 'DESC';
    public $permission = 'msorder_list';
    /** @var  xPDOQuery $query */
    protected $query;

    /**
     * @return array
     */
    public function getData()
    {
        $c = $this->modx->newQuery($this->classKey);
        $c = $this->prepareQueryBeforeCount($c);
        $c = $this->prepareQueryAfterCount($c);

        $c->prepare();
        return [
            'results' => ($c->stmt->execute()) ? $c->stmt->fetchAll(\PDO::FETCH_ASSOC) : [],
            'total' => (int)$this->getProperty('total'),
        ];
    }

    /**
     * @param xPDOQuery $c
     *
     * @return xPDOQuery
     */
    public function prepareQueryBeforeCount(xPDOQuery $c)
    {
        $this->query = clone $c;
        // getData() отдаёт строки сырым fetchAll(), поэтому хеш пароля и токен сессии
        // не читаем из базы вовсе — ограничение набора полей в PHP было бы вторым рубежом (#908).
        // Ключи экстраполей берём первыми: они расширяют набор, который остаётся в выборке.
        $extraFieldKeys = $this->extraFieldKeys();
        $c->select(
            $this->modx->getSelectColumns(
                msCustomer::class,
                'msCustomer',
                '',
                CustomerManagerFields::excludedColumns(
                    $this->modx->getFieldMeta(msCustomer::class),
                    $extraFieldKeys
                ),
                true
            )
        );
        return $c;
    }

    /**
     * @param xPDOQuery $c
     *
     * @return xPDOQuery
     */
    public function prepareQueryAfterCount(xPDOQuery $c)
    {
        $total = 0;
        $limit = (int)$this->getProperty('limit');
        $start = (int)$this->getProperty('start');

        $q = clone $c;
        $q->query['columns'] = ['SQL_CALC_FOUND_ROWS msCustomer.id'];
        $sortClassKey = $this->getSortClassKey();
        // Alias фиксирован: он должен совпадать с алиасом класса, а из запроса
        // в ORDER BY не должно попадать ничего, кроме allowlist-колонки.
        $sortAlias = 'msCustomer';
        $sort = SortParamPolicy::pickColumn(
            $this->getProperty('sort'),
            array_keys($this->modx->getFields($sortClassKey)),
            'id'
        );
        $sortKey = $this->modx->getSelectColumns($sortClassKey, $sortAlias, '', [$sort]);
        $sortDir = SortParamPolicy::direction($this->getProperty('dir'));

        $q->sortby($sortKey, $sortDir);
        if ($limit > 0) {
            $q->limit($limit, $start);
        }

        $ids = [];
        if ($q->prepare() && $q->stmt->execute()) {
            $ids = $q->stmt->fetchAll(\PDO::FETCH_COLUMN);
            $total = $this->modx->query('SELECT FOUND_ROWS()')->fetchColumn();
        }
        $ids = empty($ids) ? "(0)" : "(" . implode(',', $ids) . ")";
        $c->query['where'] = [
            [
                new xPDOQueryCondition(['sql' => 'msCustomer.id IN ' . $ids, 'conjunction' => 'AND']),
            ]
        ];
        $c->sortby($sortKey, $sortDir);

        $this->setProperty('total', $total);

        return $c;
    }

    /**
     * @param array $data
     *
     * @return array
     */
    public function iterate(array $data)
    {
        $list = [];
        $list = $this->beforeIteration($list);
        $this->currentIndex = 0;
        foreach ($data['results'] as $array) {
            $list[] = $this->prepareArray($array);
            $this->currentIndex++;
        }
        return $this->afterIteration($list);
    }

    /**
     * @param array $data
     *
     * @return array
     */
    public function prepareArray(array $data)
    {
        // iterate() зовёт prepareArray(), а не prepareRow(), поэтому набор полей
        // ограничиваем здесь — второй рубеж к исключению колонок в запросе (#908).
        $data = $this->allowedCustomerFields($data);

        $data['actions'] = [
            [
                'cls' => '',
                'icon' => 'icon icon-edit',
                'title' => $this->modx->lexicon('ms3_menu_update'),
                'action' => 'update',
                'button' => true,
                'menu' => true,
            ],
            [
                'cls' => [
                    'menu' => 'red',
                    'button' => 'red',
                ],
                'icon' => 'icon icon-trash-o',
                'title' => $this->modx->lexicon('ms3_menu_remove'),
                'multiple' => $this->modx->lexicon('ms3_menu_remove_multiple'),
                'action' => 'remove',
                'button' => true,
                'menu' => true,
            ],
        ];

        return $data;
    }

    /**
     * @param array $array
     * @param bool $count
     *
     * @return string
     */
    public function outputArray(array $array, $count = false)
    {
        if ($count === false) {
            $count = count($array);
        }

        $data = [
            'success' => true,
            'results' => $array,
            'total' => $count,
        ];

        return json_encode($data);
    }
}
