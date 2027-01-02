<?php

namespace MiniShop3\Services;

use MiniShop3\Model\msExtraField;
use MiniShop3\Model\msProductField;
use MiniShop3\Services\ExtraFields\KeyValueFieldService;
use MiniShop3\Services\ExtraFields\RepeaterFieldService;
use MiniShop3\Services\Grid\GridColumnRules;
use MiniShop3\Utils\ExtraFields;
use MODX\Revolution\modX;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

class ExtraFieldsService
{
    private modX $modx;
    private MigrationGenerator $migrationGenerator;
    private ExtraFields $extraFieldsUtil;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
        $this->migrationGenerator = new MigrationGenerator($modx);
        $this->extraFieldsUtil = new ExtraFields($modx);
    }

    /**
     * Create extra field with migration
     */
    public function createField(array $data): array
    {
        $repeaterError = $this->applyRepeaterConstraints($data);
        if ($repeaterError !== null) {
            return $repeaterError;
        }
        $keyValueError = $this->applyKeyValueConstraints($data);
        if ($keyValueError !== null) {
            return $keyValueError;
        }

        $comboError = $this->normalizeComboSelectData($data);
        if ($comboError !== null) {
            return $comboError;
        }

        $validation = $this->validateFieldData($data);
        if (!$validation['success']) {
            return $validation;
        }

        /** @var msExtraField $field */
        $field = $this->modx->newObject(msExtraField::class);
        $field->fromArray($data);

        if (!$field->save()) {
            return ['success' => false, 'message' => 'Failed to create field in database'];
        }

        try {
            $migrationFile = $this->migrationGenerator->generateAddColumnMigration($field);
        } catch (\Exception $e) {
            $field->remove();
            return ['success' => false, 'message' => 'Migration generation error: ' . $e->getMessage()];
        }

        $migrationResult = $this->runMigrations();

        if (!$migrationResult['success']) {
            $field->remove();
            @unlink($migrationFile);
            return $migrationResult;
        }

        @unlink($migrationFile);
        $this->modx->log(
            modX::LOG_LEVEL_INFO,
            "[ExtraFieldsService] Migration file deleted: " . basename($migrationFile)
        );

        $this->extraFieldsUtil->loadMap();
        $this->extraFieldsUtil->clearCache();

        // Only create msProductField for product-related models
        if ($field->get('class') === 'MiniShop3\\Model\\msProductData') {
            $this->createProductFieldFromExtra($field);
        }

        return [
            'success' => true,
            'message' => 'Field created successfully',
            'data' => $field->toArray(),
            'migration' => basename($migrationFile),
            'output' => $migrationResult['output'] ?? ''
        ];
    }

    /**
     * Delete extra field
     */
    public function deleteField(int $id): array
    {
        /** @var msExtraField $field */
        $field = $this->modx->getObject(msExtraField::class, $id);

        if (!$field) {
            return ['success' => false, 'message' => 'Field not found'];
        }

        $class = (string) $field->get('class');
        $migrationName = null;
        $migrationOutput = '';

        // STI / unsupported hosts (e.g. legacy msProduct): metadata only — never ALTER site_content.
        if ($this->migrationGenerator->canHostExtraField($class)) {
            try {
                $migrationFile = $this->migrationGenerator->generateDropColumnMigration($field);
            } catch (\Exception $e) {
                return ['success' => false, 'message' => 'Migration generation error: ' . $e->getMessage()];
            }

            $migrationResult = $this->runMigrations();

            if (!$migrationResult['success']) {
                @unlink($migrationFile);
                return $migrationResult;
            }

            $migrationName = basename($migrationFile);
            $migrationOutput = $migrationResult['output'] ?? '';
            @unlink($migrationFile);
            $this->modx->log(
                modX::LOG_LEVEL_INFO,
                "[ExtraFieldsService] Migration file deleted: {$migrationName}"
            );
        } else {
            $this->modx->log(
                modX::LOG_LEVEL_INFO,
                "[ExtraFieldsService] Skipping drop migration for unsupported class {$class}; removing metadata only"
            );
        }

        // Only delete msProductField for product-related models
        if ($class === 'MiniShop3\\Model\\msProductData') {
            $this->deleteProductFieldsByName($field->get('key'));
        }

        $field->remove();

        $this->extraFieldsUtil->clearCache();

        return [
            'success' => true,
            'message' => 'Field deleted successfully',
            'migration' => $migrationName,
            'output' => $migrationOutput,
        ];
    }

    /**
     * Get list of all extra fields
     */
    public function getFields(array $criteria = []): array
    {
        $c = $this->modx->newQuery(msExtraField::class);

        if (!empty($criteria)) {
            $c->where($criteria);
        }

        $c->sortby('id', 'ASC');

        $fields = $this->modx->getCollection(msExtraField::class, $c);

        $result = [];
        foreach ($fields as $field) {
            $result[] = $this->formatField($field);
        }

        return $result;
    }

    /**
     * Get single extra field by ID (with column_exists flag).
     *
     * @return array<string, mixed>|null
     */
    public function getField(int $id): ?array
    {
        /** @var msExtraField|null $field */
        $field = $this->modx->getObject(msExtraField::class, $id);

        if (!$field) {
            return null;
        }

        return $this->formatField($field);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatField(msExtraField $field): array
    {
        $data = $field->toArray();

        $data['column_exists'] = $this->extraFieldsUtil->columnExists(
            $field->get('class'),
            $field->get('key')
        );

        return $data;
    }

    /**
     * Validate field data
     */
    private function validateFieldData(array $data): array
    {
        $this->modx->lexicon->load('minishop3:default');

        $required = ['class', 'key', 'dbtype', 'phptype'];

        foreach ($required as $fieldName) {
            if (empty($data[$fieldName])) {
                return [
                    'success' => false,
                    'message' => $this->modx->lexicon('ms3_err_ns'),
                    'field' => $fieldName
                ];
            }
        }

        if (!$this->migrationGenerator->canHostExtraField((string) $data['class'])) {
            return [
                'success' => false,
                'message' => $this->modx->lexicon('ms3_err_extra_field_class_unsupported'),
                'field' => 'class',
            ];
        }

        $key = (string) $data['key'];
        $keyClass = GridColumnRules::classifySqlIdentifier($key);
        if ($keyClass === GridColumnRules::CLASSIFY_INVALID) {
            return [
                'success' => false,
                'message' => $this->modx->lexicon('ms3_err_extra_field_key_invalid'),
                'field' => 'key',
            ];
        }
        if ($keyClass === GridColumnRules::CLASSIFY_RESERVED) {
            return [
                'success' => false,
                'message' => $this->modx->lexicon('ms3_err_extra_field_key_reserved', [
                    'key' => $key,
                    'suggestion' => GridColumnRules::suggestSqlIdentifierAlternative($key),
                ]),
                'field' => 'key',
            ];
        }

        $exists = $this->modx->getObject(msExtraField::class, [
            'class' => $data['class'],
            'key' => $data['key']
        ]);

        if ($exists) {
            return [
                'success' => false,
                'message' => "Field with name '{$data['key']}' already exists for class '{$data['class']}'",
                'field' => 'key'
            ];
        }

        if ($this->extraFieldsUtil->columnExists($data['class'], $data['key'])) {
            return [
                'success' => false,
                'message' => "Column '{$data['key']}' already exists in table",
                'field' => 'key'
            ];
        }

        return ['success' => true];
    }

    /**
     * Run all pending migrations
     */
    private function runMigrations(): array
    {
        try {
            $componentPath = MODX_CORE_PATH . 'components/minishop3/';
            $vendorAutoload = $componentPath . 'vendor/autoload.php';
            $phinxConfig = $componentPath . 'phinx.php';

            if (!file_exists($vendorAutoload)) {
                return ['success' => false, 'message' => 'Phinx is not installed. Run composer install'];
            }

            if (!file_exists($phinxConfig)) {
                return ['success' => false, 'message' => 'Phinx configuration not found'];
            }

            $configArray = require $phinxConfig;
            $config = new Config($configArray);

            $input = new StringInput('');
            $output = new BufferedOutput();

            $manager = new Manager($config, $input, $output);

            $manager->migrate('production');

            $outputText = $output->fetch();

            $this->modx->log(modX::LOG_LEVEL_INFO, '[ExtraFieldsService] Migrations executed successfully');

            return [
                'success' => true,
                'output' => $outputText
            ];
        } catch (\Exception $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[ExtraFieldsService] Migration error: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Migration execution error: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ];
        }
    }

    /**
     * Automatically create msProductField when creating msExtraField
     */
    private function createProductFieldFromExtra(msExtraField $extraField): void
    {
        /** @var msProductField $productField */
        $productField = $this->modx->newObject(msProductField::class);

        $config = null;
        if ($extraField->get('xtype') === 'ms3-combo-select') {
            $selectConfig = $this->buildComboSelectConfig($extraField);
            $config = !empty($selectConfig) ? $selectConfig : null;
        } elseif ($extraField->get('xtype') === RepeaterFieldService::XTYPE && $extraField->get('repeater_config')) {
            $config = [
                'repeater_config' => $this->getRepeaterFieldService()->parseConfig(
                    $extraField->get('repeater_config')
                ),
            ];
        } elseif ($extraField->get('xtype') === KeyValueFieldService::XTYPE && $extraField->get('key_value_config')) {
            $config = [
                'key_value_config' => $this->getKeyValueFieldService()->parseConfig(
                    $extraField->get('key_value_config')
                ),
            ];
        }

        $width = $this->isWideFieldXtype($extraField->get('xtype')) ? 12 : 6;

        $productField->fromArray([
            'name' => $extraField->get('key'),
            'label' => $extraField->get('label') ?: $extraField->get('key'),
            'description' => $extraField->get('description'),
            'xtype' => $extraField->get('xtype') ?: 'textfield',
            'section' => null,
            'visible' => $extraField->get('active') ? 1 : 0,
            'required' => 0,
            'sort_order' => 999,
            'width' => $width,
            'is_system' => 0,
            'is_default' => 0,
            'config' => $config,
        ]);

        if ($productField->save()) {
            $this->modx->log(
                modX::LOG_LEVEL_INFO,
                "[ExtraFieldsService] Auto-created msProductField: {$extraField->get('key')}"
            );
        } else {
            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                "[ExtraFieldsService] Failed to auto-create msProductField: {$extraField->get('key')}"
            );
        }
    }

    /**
     * Update extra field (metadata only, without DB structure changes)
     *
     * @param int $id Field ID
     * @param array $data Data to update
     * @return array
     */
    public function updateField(int $id, array $data): array
    {
        /** @var msExtraField $field */
        $field = $this->modx->getObject(msExtraField::class, $id);

        if (!$field) {
            return ['success' => false, 'message' => 'Field not found'];
        }

        if (($data['xtype'] ?? $field->get('xtype')) === RepeaterFieldService::XTYPE) {
            $repeaterPayload = array_merge($field->toArray(), $data);
            $repeaterError = $this->applyRepeaterConstraints($repeaterPayload);
            if ($repeaterError !== null) {
                return $repeaterError;
            }
            $data['repeater_config'] = $repeaterPayload['repeater_config'] ?? null;
        }
        if (($data['xtype'] ?? $field->get('xtype')) === KeyValueFieldService::XTYPE) {
            $keyValuePayload = array_merge($field->toArray(), $data);
            $keyValueError = $this->applyKeyValueConstraints($keyValuePayload);
            if ($keyValueError !== null) {
                return $keyValueError;
            }
            $data['key_value_config'] = $keyValuePayload['key_value_config'] ?? null;
        }
        if (($data['xtype'] ?? $field->get('xtype')) === 'ms3-combo-select') {
            $comboPayload = array_merge($field->toArray(), $data);
            $comboError = $this->normalizeComboSelectData($comboPayload);
            if ($comboError !== null) {
                return $comboError;
            }
            $data['select_options'] = $comboPayload['select_options'] ?? null;
            $data['combo_config'] = $comboPayload['combo_config'] ?? null;
        }

        $allowedFields = [
            'label',
            'description',
            'xtype',
            'active',
            'select_options',
            'combo_config',
            'repeater_config',
            'key_value_config',
        ];

        // Per-field null semantics:
        //   - `description`, `select_options` (optional text/json): null = clear
        //   - `label`, `xtype`, `active` (required for rendering): null skipped — a partial
        //     payload with `xtype: null` would silently break the field's UI.
        $nullClearable = ['description', 'select_options', 'combo_config', 'repeater_config', 'key_value_config'];

        foreach ($allowedFields as $fieldName) {
            if (!array_key_exists($fieldName, $data)) {
                continue;
            }
            $value = $data[$fieldName];

            if ($value === null && !in_array($fieldName, $nullClearable, true)) {
                continue;
            }

            $field->set($fieldName, $value);
        }

        if ($field->get('xtype') !== RepeaterFieldService::XTYPE) {
            $field->set('repeater_config', null);
        }
        if ($field->get('xtype') !== KeyValueFieldService::XTYPE) {
            $field->set('key_value_config', null);
        }
        if ($field->get('xtype') !== 'ms3-combo-select') {
            $field->set('select_options', null);
            $field->set('combo_config', null);
        }

        if (!$field->save()) {
            return ['success' => false, 'message' => 'Failed to update field in database'];
        }

        // Only update msProductField for product-related models
        if ($field->get('class') === 'MiniShop3\\Model\\msProductData') {
            $this->updateProductFieldFromExtra($field);
        }

        $this->extraFieldsUtil->clearCache();

        return [
            'success' => true,
            'message' => 'Field updated successfully',
            'data' => $field->toArray()
        ];
    }

    /**
     * Update msProductField based on msExtraField
     *
     * @param msExtraField $extraField
     * @return void
     */
    private function updateProductFieldFromExtra(msExtraField $extraField): void
    {
        $productField = $this->modx->getObject(msProductField::class, ['name' => $extraField->get('key')]);

        if ($productField) {
            $productField->set('label', $extraField->get('label') ?: $extraField->get('key'));
            $productField->set('description', $extraField->get('description'));
            $productField->set('xtype', $extraField->get('xtype') ?: 'textfield');
            $productField->set('visible', $extraField->get('active') ? 1 : 0);

            // Update config for ms3-combo-select
            $config = $productField->get('config') ?: [];
            if ($extraField->get('xtype') === 'ms3-combo-select') {
                $selectConfig = $this->buildComboSelectConfig($extraField);
                if (array_key_exists('select_options', $selectConfig)) {
                    $config['select_options'] = $selectConfig['select_options'];
                } else {
                    unset($config['select_options']);
                }
                if (array_key_exists('combo_config', $selectConfig)) {
                    $config['combo_config'] = $selectConfig['combo_config'];
                } else {
                    unset($config['combo_config']);
                }
                unset($config['repeater_config'], $config['key_value_config']);
            } elseif ($extraField->get('xtype') === RepeaterFieldService::XTYPE) {
                $config['repeater_config'] = $this->getRepeaterFieldService()->parseConfig(
                    $extraField->get('repeater_config')
                );
                unset($config['select_options'], $config['key_value_config']);
            } elseif ($extraField->get('xtype') === KeyValueFieldService::XTYPE) {
                $config['key_value_config'] = $this->getKeyValueFieldService()->parseConfig(
                    $extraField->get('key_value_config')
                );
                unset($config['select_options'], $config['repeater_config']);
            } else {
                unset($config['select_options'], $config['repeater_config'], $config['key_value_config']);
            }

            if ($this->isWideFieldXtype($extraField->get('xtype'))) {
                $productField->set('width', 12);
            }
            $productField->set('config', !empty($config) ? $config : null);

            if ($productField->save()) {
                $this->modx->log(
                    modX::LOG_LEVEL_INFO,
                    "[ExtraFieldsService] Updated msProductField: {$extraField->get('key')}"
                );
            } else {
                $this->modx->log(
                    modX::LOG_LEVEL_WARN,
                    "[ExtraFieldsService] Failed to update msProductField: {$extraField->get('key')}"
                );
            }
        }
    }

    /**
     * Delete msProductField by name (CASCADE delete)
     */
    private function deleteProductFieldsByName(string $fieldName): void
    {
        $fields = $this->modx->getCollection(msProductField::class, ['name' => $fieldName]);

        foreach ($fields as $field) {
            $field->remove();
        }

        $this->modx->log(modX::LOG_LEVEL_INFO, "[ExtraFieldsService] Deleted msProductField: {$fieldName}");
    }

    /**
     * Normalize and validate ms3-combo-select source configuration.
     *
     * @param array<string, mixed> $data
     * @return array{success: false, message: string}|null
     */
    private function normalizeComboSelectData(array &$data): ?array
    {
        if (($data['xtype'] ?? '') !== 'ms3-combo-select') {
            if (array_key_exists('combo_config', $data)) {
                $data['combo_config'] = null;
            }
            if (($data['xtype'] ?? '') !== 'ms3-combo-select' && array_key_exists('select_options', $data)) {
                // keep select_options only for combo-select
                $data['select_options'] = null;
            }
            return null;
        }

        $sourceType = 'static';
        $rawConfig = $data['combo_config'] ?? null;
        $config = $this->parseComboConfig($rawConfig);
        if ($rawConfig !== null && $rawConfig !== '' && $config === null) {
            return ['success' => false, 'message' => 'Invalid combo_config JSON'];
        }

        $configArr = is_array($config) ? $config : [];
        if (is_array($configArr['source'] ?? null)) {
            $sourceType = (string) ($configArr['source']['type'] ?? 'static');
        }

        if ($sourceType === '' || $sourceType === 'static') {
            $data['combo_config'] = null;
            if (isset($data['select_options']) && is_array($data['select_options'])) {
                $data['select_options'] = json_encode($data['select_options'], JSON_UNESCAPED_UNICODE);
            }
            return null;
        }

        if ($sourceType !== 'model') {
            return ['success' => false, 'message' => 'Unsupported combo source type: ' . $sourceType];
        }

        $source = $configArr['source'];
        $class = (string) ($source['class'] ?? '');
        if ($class === '' || !class_exists($class) || !is_subclass_of($class, \xPDO\Om\xPDOObject::class)) {
            return ['success' => false, 'message' => 'Invalid combo source class'];
        }
        if ($this->isDeniedComboClass($class)) {
            return ['success' => false, 'message' => 'This model class is not allowed for combo source'];
        }

        $valueField = $this->sanitizeFieldName((string) ($source['valueField'] ?? 'id'));
        $labelField = $this->sanitizeFieldName((string) ($source['labelField'] ?? 'name'));
        if ($valueField === null || $labelField === null) {
            return ['success' => false, 'message' => 'Invalid combo source field name'];
        }

        $labelTemplate = $source['labelTemplate'] ?? null;
        if ($labelTemplate !== null && !is_string($labelTemplate)) {
            return ['success' => false, 'message' => 'Invalid combo labelTemplate'];
        }

        $where = $source['where'] ?? [];
        if (!is_array($where) || !$this->isSafeWhere($where)) {
            return ['success' => false, 'message' => 'Invalid combo where filter'];
        }

        $sort = $source['sort'] ?? [];
        if (!is_array($sort)) {
            return ['success' => false, 'message' => 'Invalid combo sort'];
        }
        $normalizedSort = [];
        foreach ($sort as $field => $dir) {
            $safeField = $this->sanitizeFieldName((string) $field);
            $dirValue = strtoupper(is_string($dir) ? $dir : 'ASC');
            if ($safeField === null || !in_array($dirValue, ['ASC', 'DESC'], true)) {
                return ['success' => false, 'message' => 'Invalid combo sort'];
            }
            $normalizedSort[$safeField] = $dirValue;
        }

        $limit = (int) ($source['limit'] ?? 500);
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 500) {
            $limit = 500;
        }

        $normalized = [
            'source' => [
                'type' => 'model',
                'class' => $class,
                'valueField' => $valueField,
                'labelField' => $labelField,
                'where' => $where,
                'sort' => $normalizedSort,
                'limit' => $limit,
            ],
        ];
        if (is_string($labelTemplate) && trim($labelTemplate) !== '') {
            $normalized['source']['labelTemplate'] = $labelTemplate;
        }

        $data['combo_config'] = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        $data['select_options'] = null;
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseComboConfig(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function sanitizeFieldName(string $field): ?string
    {
        $field = trim($field);
        if ($field === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field) !== 1) {
            return null;
        }
        return $field;
    }

    private function isDeniedComboClass(string $class): bool
    {
        $denied = [
            'MODX\\Revolution\\modUser',
            'MODX\\Revolution\\modUserProfile',
            'MODX\\Revolution\\modUserSetting',
            'MODX\\Revolution\\modUserMessage',
            'MODX\\Revolution\\modUserGroupMember',
            'MODX\\Revolution\\modUserGroupRole',
            'MODX\\Revolution\\modSession',
            'MODX\\Revolution\\modDbRegisterQueue',
            'MODX\\Revolution\\Registry\\modDbRegisterQueue',
            'modUser',
            'modUserProfile',
        ];
        return in_array($class, $denied, true);
    }

    /**
     * Validate stored source before runtime resolution (defense against tampered DB rows).
     *
     * @param array<string,mixed> $source
     * @return array<string,mixed>|null
     */
    private function normalizeComboSourceForResolve(array $source): ?array
    {
        if (($source['type'] ?? '') !== 'model') {
            return $source;
        }

        $class = (string) ($source['class'] ?? '');
        if ($class === '' || !class_exists($class) || !is_subclass_of($class, \xPDO\Om\xPDOObject::class)) {
            return null;
        }
        if ($this->isDeniedComboClass($class)) {
            return null;
        }

        $valueField = $this->sanitizeFieldName((string) ($source['valueField'] ?? 'id'));
        $labelField = $this->sanitizeFieldName((string) ($source['labelField'] ?? 'name'));
        if ($valueField === null || $labelField === null) {
            return null;
        }

        $where = $source['where'] ?? [];
        if (!is_array($where) || !$this->isSafeWhere($where)) {
            return null;
        }

        $sort = $source['sort'] ?? [];
        if (!is_array($sort)) {
            return null;
        }
        $normalizedSort = [];
        foreach ($sort as $field => $dir) {
            $safeField = $this->sanitizeFieldName((string) $field);
            $dirValue = strtoupper(is_string($dir) ? $dir : 'ASC');
            if ($safeField === null || !in_array($dirValue, ['ASC', 'DESC'], true)) {
                return null;
            }
            $normalizedSort[$safeField] = $dirValue;
        }

        $limit = (int) ($source['limit'] ?? 500);
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 500) {
            $limit = 500;
        }

        $normalized = [
            'type' => 'model',
            'class' => $class,
            'valueField' => $valueField,
            'labelField' => $labelField,
            'where' => $where,
            'sort' => $normalizedSort,
            'limit' => $limit,
        ];
        $labelTemplate = $source['labelTemplate'] ?? null;
        if (is_string($labelTemplate) && trim($labelTemplate) !== '') {
            $normalized['labelTemplate'] = $labelTemplate;
        }
        return $normalized;
    }

    /**
     * Allow only simple scalar/array where structures (no raw SQL snippets).
     */
    private function isSafeWhere(array $where): bool
    {
        foreach ($where as $key => $value) {
            if (is_string($key)) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_.:`-]*$/', $key) !== 1) {
                    return false;
                }
            }
            // int keys are allowed (list-style where fragments).

            if (is_array($value)) {
                if (!$this->isSafeWhere($value)) {
                    return false;
                }
                continue;
            }
            if (!is_scalar($value) && $value !== null) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildComboSelectConfig(msExtraField $extraField): array
    {
        $config = [];
        $selectOptions = $extraField->get('select_options');
        if (is_string($selectOptions) && $selectOptions !== '') {
            $config['select_options'] = $selectOptions;
        }
        $comboConfig = $this->parseComboConfig($extraField->get('combo_config'));
        if ($comboConfig !== null) {
            $config['combo_config'] = $comboConfig;
        }
        if ($extraField->get('id')) {
            $config['extra_field_id'] = (int) $extraField->get('id');
        }
        return $config;
    }

    /**
     * Resolve options for an extra field's combo_config.
     *
     * @return list<array{value:mixed,label:string}>
     */
    public function resolveExtraFieldComboOptions(int $id): array
    {
        $field = $this->modx->getObject(msExtraField::class, $id);
        if (!$field) {
            return [];
        }
        return $this->resolveComboOptionsForField($field);
    }

    /**
     * @return list<array{value:mixed,label:string}>
     */
    public function resolveComboOptionsForField(msExtraField $field): array
    {
        $config = $this->parseComboConfig($field->get('combo_config'));
        $source = is_array($config) && is_array($config['source'] ?? null) ? $config['source'] : null;
        if (!$source) {
            return [];
        }
        $normalized = $this->normalizeComboSourceForResolve($source);
        if ($normalized === null) {
            return [];
        }
        // Reuse ComboConfigManager resolver (model/static) after normalization.
        if (!$this->modx->services->has('ms3_combo_config_manager')) {
            return [];
        }
        /** @var \MiniShop3\Services\ComboConfigManager $combo */
        $combo = $this->modx->services->get('ms3_combo_config_manager');
        $options = $combo->resolveSelectOptions($normalized);
        return is_array($options) ? array_values($options) : [];
    }

    /**
     * Enrich field array with resolved combo options when combo_config is model-backed.
     *
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    public function enrichFieldWithResolvedOptions(array $field): array
    {
        $config = $this->parseComboConfig($field['combo_config'] ?? null);
        $source = is_array($config) && is_array($config['source'] ?? null) ? $config['source'] : null;
        if (($field['xtype'] ?? '') !== 'ms3-combo-select' || !$source || ($source['type'] ?? '') !== 'model') {
            return $field;
        }
        try {
            $normalized = $this->normalizeComboSourceForResolve($source);
            if ($normalized === null) {
                $field['resolved_options'] = [];
                return $field;
            }
            if (!$this->modx->services->has('ms3_combo_config_manager')) {
                $field['resolved_options'] = [];
                return $field;
            }
            /** @var \MiniShop3\Services\ComboConfigManager $combo */
            $combo = $this->modx->services->get('ms3_combo_config_manager');
            $field['resolved_options'] = array_values($combo->resolveSelectOptions($normalized));
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, '[ExtraFieldsService] combo resolve failed: ' . $e->getMessage());
            $field['resolved_options'] = [];
        }
        return $field;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: false, message: string}|null
     */
    private function applyRepeaterConstraints(array &$data): ?array
    {
        if (($data['xtype'] ?? '') !== RepeaterFieldService::XTYPE) {
            return null;
        }

        $data['dbtype'] = 'json';
        $data['phptype'] = 'json';
        $data['precision'] = '';
        $data['null'] = true;

        $configValidation = $this->getRepeaterFieldService()->validateConfigSchema($data['repeater_config'] ?? '');
        if (!$configValidation['success']) {
            return [
                'success' => false,
                'message' => $configValidation['message'] ?? 'Invalid repeater configuration',
            ];
        }

        $data['repeater_config'] = $this->getRepeaterFieldService()->encodeConfig($configValidation['config']);

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: false, message: string}|null
     */
    private function applyKeyValueConstraints(array &$data): ?array
    {
        if (($data['xtype'] ?? '') !== KeyValueFieldService::XTYPE) {
            return null;
        }

        $data['dbtype'] = 'json';
        $data['phptype'] = 'json';
        $data['precision'] = '';
        $data['null'] = true;

        $configValidation = $this->getKeyValueFieldService()->validateConfigSchema($data['key_value_config'] ?? '');
        if (!$configValidation['success']) {
            return [
                'success' => false,
                'message' => $configValidation['message'] ?? 'Invalid key-value configuration',
            ];
        }

        $data['key_value_config'] = $this->getKeyValueFieldService()->encodeConfig($configValidation['config']);

        return null;
    }

    private function getRepeaterFieldService(): RepeaterFieldService
    {
        /** @var RepeaterFieldService $service */
        $service = $this->modx->services->get('ms3_repeater_field');

        return $service;
    }

    private function getKeyValueFieldService(): KeyValueFieldService
    {
        /** @var KeyValueFieldService $service */
        $service = $this->modx->services->get('ms3_key_value_field');

        return $service;
    }

    private function isWideFieldXtype(?string $xtype): bool
    {
        return in_array($xtype, [RepeaterFieldService::XTYPE, KeyValueFieldService::XTYPE], true);
    }
}
