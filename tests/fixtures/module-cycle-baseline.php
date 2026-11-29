<?php
/**
 * Module-cycle register (#3025) — generated.
 * Regenerate: FFC_UPDATE_CYCLE_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary
 * Each entry is a pair of modules that depend on each other. The guard fails
 * on a pair NOT listed here (a new cycle) and on a listed pair that no longer
 * exists (a cycle broken — tighten the register).
 */

return array(
	'API<->Audience',
	'API<->SelfScheduling',
	'Admin<->Audience',
	'Admin<->DateMessages',
	'Admin<->Recruitment',
	'Admin<->Reregistration',
	'Admin<->Settings',
	'Audience<->Reregistration',
	'Audience<->Scheduling',
	'Core<->Reregistration',
	'Core<->Settings',
	'Frontend<->SelfScheduling',
	'Generators<->SelfScheduling',
	'Integrations<->Submissions',
	'Maintenance<->Migrations',
	'Recruitment<->Shortcodes',
	'Security<->Settings',
	'Services<->UserDashboard',
);
