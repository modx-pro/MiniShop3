<?php

namespace MiniShop3\Model;

use xPDO\Om\xPDOSimpleObject;

/**
 * Class msOptionGroup
 *
 * Groups product options with a stable, MS3-owned identity: simple CRUD,
 * deterministic sort ordering and no dependency on the MODX category tree.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property int $sort_order
 * @property string $created_at
 * @property string|null $updated_at
 *
 * @property msOption[] $Options Options assigned to this group
 *
 * @package MiniShop3\Model
 */
class msOptionGroup extends xPDOSimpleObject
{
}
