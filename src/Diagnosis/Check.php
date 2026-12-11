<?php
/**
 * A diagnosis check (SPEC §9 #7). Add your own with the perfcron_diagnosis_checks filter.
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Diagnosis;

/**
 * One check: looks at one thing and says what is wrong and how to fix it.
 */
interface Check {

	/**
	 * Run the check. May throw; the runner reports that as an `error` result.
	 */
	public function run(): Result;
}
