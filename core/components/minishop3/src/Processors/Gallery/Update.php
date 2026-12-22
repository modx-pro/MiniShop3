<?php

namespace MiniShop3\Processors\Gallery;

use MiniShop3\Model\msProduct;
use MiniShop3\Model\msProductFile;
use MODX\Revolution\Processors\Model\UpdateProcessor;

class Update extends UpdateProcessor
{
    use GuardsProductDocumentTrait;

    /** Поля, которые разрешено менять из запроса; остальное — mass assignment. */
    private const EDITABLE_PROPERTIES = ['id', 'file', 'name', 'description'];

    public $classKey = msProductFile::class;
    public $languageTopics = ['core:default', 'minishop3:default'];
    public $permission = 'msproductfile_save';
    /** @var msProductFile $object */
    public $object;
    protected $old_name = null;

    /**
     * msProductFile не modAccessibleObject, поэтому базовый UpdateProcessor
     * поднимал по id файл любого товара, включая закрытый группой ресурсов (#922).
     *
     * @return bool|string
     */
    public function initialize()
    {
        $initialized = parent::initialize();
        if ($initialized !== true) {
            return $initialized;
        }

        if (!$this->fileDocumentAllowed($this->object)) {
            return $this->productDocumentDeniedMessage();
        }

        return true;
    }

    /**
     * @return array|bool|string
     */
    public function beforeSet()
    {
        if (!$this->getProperty('id')) {
            return $this->failure($this->modx->lexicon('ms3_gallery_err_ns'));
        }

        // Массовое присвоение: базовый UpdateProcessor пишет в объект все
        // свойства запроса, а ACL проверен только для исходного файла.
        // Менять из запроса можно только метаданные; product_id/path/url и
        // прочие служебные поля читаются из БД.
        foreach (array_keys($this->getProperties()) as $property) {
            if (!in_array($property, self::EDITABLE_PROPERTIES, true)) {
                $this->unsetProperty($property);
            }
        }

        foreach (['file', 'name'] as $v) {
            $value = trim($this->getProperty($v));
            if (empty($value)) {
                $this->addFieldError($v, $this->modx->lexicon('field_required'));
            } else {
                $this->setProperty($v, $value);
            }
        }
        $this->old_name = $this->object->get('file');

        return parent::beforeSet();
    }


    /**
     * @return bool
     */
    public function afterSave()
    {
        $extension = pathinfo($this->old_name, PATHINFO_EXTENSION);
        $file = preg_replace('#\.' . $extension . '$#i', '', $this->object->get('file'));
        $file .= '.' . $extension;
        if ($this->old_name != $file) {
            $this->object->rename($this->object->get('file'), $this->old_name);
        } else {
            $this->object->set('file', $this->old_name);
            $this->object->save();
        }

        $children = $this->object->getMany('Children');
        if (!empty($children)) {
            /** @var msProductFile $child */
            foreach ($children as $child) {
                $child->fromArray([
                    'name' => $this->object->get('name'),
                    'description' => $this->object->get('description'),
                ]);
                $child->save();
            }
        }

        if ($product = $this->object->getOne('Product')) {
            $productData = $product->getOne('Data');
            if ($productData) {
                /** @var \MiniShop3\Services\Product\ProductImageService $imageService */
                $imageService = $this->modx->services->get('ms3_product_image');
                if ($imageService) {
                    $imageService->updateProductImage($productData);
                }
            }
        }

        return parent::afterSave();
    }
}
