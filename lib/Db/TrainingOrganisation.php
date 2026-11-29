<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

/**
 * @method string getName()
 * @method void setName(string $v)
 * @method string getNameLc()
 * @method void setNameLc(string $v)
 * @method string getCreatedBy()
 * @method void setCreatedBy(string $v)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $v)
 */
class TrainingOrganisation extends BaseEntity {
	protected string $name = '';
	protected string $nameLc = '';
	protected string $createdBy = '';
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('createdAt', 'integer');
	}
}
