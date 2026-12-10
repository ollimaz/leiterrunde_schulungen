<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeSchulungen\Db;

use OCA\Leiterrunde\Db\BaseEntity;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getName()
 * @method void setName(string $v)
 * @method int getValidityMonths()
 * @method void setValidityMonths(int $v)
 * @method string getMinHours()
 * @method void setMinHours(string $v)
 * @method ?int getParentId()
 * @method void setParentId(?int $v)
 * @method bool getRequired()
 * @method void setRequired(bool $v)
 * @method bool getRequiredForEvent()
 * @method void setRequiredForEvent(bool $v)
 * @method int getSort()
 * @method void setSort(int $v)
 * @method bool getActive()
 * @method void setActive(bool $v)
 * @method ?string getApproverUsers()
 * @method void setApproverUsers(?string $v)
 * @method ?string getApproverGroups()
 * @method void setApproverGroups(?string $v)
 */
class TrainingType extends BaseEntity {
	protected string $name = '';
	protected int $validityMonths = 0;
	protected string $minHours = '0';
	protected ?int $parentId = null;
	protected bool $required = false;
	protected bool $requiredForEvent = false;
	protected int $sort = 0;
	protected bool $active = true;
	protected ?string $approverUsers = null;
	protected ?string $approverGroups = null;

	public function __construct() {
		$this->addType('validityMonths', 'integer');
		$this->addType('parentId', 'integer');
		$this->addType('required', 'boolean');
		$this->addType('requiredForEvent', 'boolean');
		$this->addType('sort', 'integer');
		$this->addType('active', 'boolean');
	}

	/** @return string[] */
	public function approverUsers(): array {
		return self::decodeIdList($this->approverUsers);
	}

	/** @return string[] */
	public function approverGroups(): array {
		return self::decodeIdList($this->approverGroups);
	}

	/** @return string[] */
	private static function decodeIdList(?string $json): array {
		if ($json === null || $json === '') {
			return [];
		}
		$decoded = json_decode($json, true);
		if (!is_array($decoded) || !array_is_list($decoded) || count(array_filter($decoded, 'is_string')) !== count($decoded)) {
			return ["\0invalid-approver-list"];
		}
		return $decoded;
	}

	public function jsonSerialize(): array {
		$out = parent::jsonSerialize();
		$out['approver_users'] = $this->approverUsers();
		$out['approver_groups'] = $this->approverGroups();
		return $out;
	}
}
