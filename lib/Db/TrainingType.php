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
 * @method ?string getViewerUsers()
 * @method void setViewerUsers(?string $v)
 * @method ?string getViewerGroups()
 * @method void setViewerGroups(?string $v)
 * @method ?string getEditorUsers()
 * @method void setEditorUsers(?string $v)
 * @method ?string getEditorGroups()
 * @method void setEditorGroups(?string $v)
 * @method bool getIsFz()
 * @method void setIsFz(bool $v)
 * @method bool getAllowOwnSubmit()
 * @method void setAllowOwnSubmit(bool $v)
 * @method ?string getFormConfig()
 * @method void setFormConfig(?string $v)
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
	protected ?string $viewerUsers = null;
	protected ?string $viewerGroups = null;
	protected ?string $editorUsers = null;
	protected ?string $editorGroups = null;
	protected bool $isFz = false;
	protected bool $allowOwnSubmit = true;
	protected ?string $formConfig = null;

	public function __construct() {
		$this->addType('validityMonths', 'integer');
		$this->addType('parentId', 'integer');
		$this->addType('required', 'boolean');
		$this->addType('requiredForEvent', 'boolean');
		$this->addType('sort', 'integer');
		$this->addType('active', 'boolean');
		$this->addType('isFz', 'boolean');
		$this->addType('allowOwnSubmit', 'boolean');
	}

	public const FORM_MODE_HIDDEN = 'hidden';
	public const FORM_MODE_OPTIONAL = 'optional';
	public const FORM_MODE_REQUIRED = 'required';
	public const FORM_FIELD_KEYS = ['file', 'title', 'organisation', 'hours', 'notes'];

	public static function defaultFormConfig(string $hoursMode = self::FORM_MODE_OPTIONAL, string $fileMode = self::FORM_MODE_REQUIRED): array {
		return ['fields' => [
			'file' => $fileMode,
			'title' => self::FORM_MODE_OPTIONAL,
			'organisation' => self::FORM_MODE_OPTIONAL,
			'hours' => $hoursMode,
			'notes' => self::FORM_MODE_OPTIONAL,
		]];
	}

	/** Validate and complete the administrator-supplied built-in field configuration. */
	public static function normalizeFormConfig(array $config): array {
		if (array_diff(array_keys($config), ['fields']) !== []) {
			throw new \InvalidArgumentException('Invalid form configuration');
		}
		$fields = $config['fields'] ?? [];
		if (!is_array($fields) || array_diff(array_keys($fields), self::FORM_FIELD_KEYS) !== []) {
			throw new \InvalidArgumentException('Invalid form configuration');
		}
		$out = self::defaultFormConfig();
		foreach (self::FORM_FIELD_KEYS as $field) {
			if (!array_key_exists($field, $fields)) {
				continue;
			}
			$mode = $fields[$field];
			if (!is_string($mode) || !in_array($mode, [self::FORM_MODE_HIDDEN, self::FORM_MODE_OPTIONAL, self::FORM_MODE_REQUIRED], true)) {
				throw new \InvalidArgumentException('Invalid form configuration');
			}
			$out['fields'][$field] = $mode;
		}
		return $out;
	}

	/** Stored configuration is already validated on write; malformed legacy data falls back to safe defaults. */
	public function formConfig(): array {
		if ($this->formConfig === null || $this->formConfig === '') {
			return self::defaultFormConfig();
		}
		try {
			$decoded = json_decode($this->formConfig, true, 512, JSON_THROW_ON_ERROR);
			return is_array($decoded) ? self::normalizeFormConfig($decoded) : self::defaultFormConfig();
		} catch (\Throwable) {
			return self::defaultFormConfig();
		}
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
	public function viewerUsers(): array {
		return self::decodeIdList($this->viewerUsers);
	}

	/** @return string[] */
	public function viewerGroups(): array {
		return self::decodeIdList($this->viewerGroups);
	}

	/** @return string[] */
	public function editorUsers(): array {
		return self::decodeIdList($this->editorUsers);
	}

	/** @return string[] */
	public function editorGroups(): array {
		return self::decodeIdList($this->editorGroups);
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
		$out['viewer_users'] = $this->viewerUsers();
		$out['viewer_groups'] = $this->viewerGroups();
		$out['editor_users'] = $this->editorUsers();
		$out['editor_groups'] = $this->editorGroups();
		$out['form_config'] = $this->formConfig();
		return $out;
	}
}
