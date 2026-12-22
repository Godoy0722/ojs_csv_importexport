{**
 * plugins/importexport/csv/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 Simon Fraser University
 * Copyright (c) 2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * CSV Import form displayed on the plugin's own page.
 *}
{extends file="layouts/backend.tpl"}

{block name="page"}
	<h1 class="app__pageHeading">
		{translate key="plugins.importexport.csv.displayName"}
	</h1>

	<tabs :track-history="true">
		<tab id="standardize" label="{translate key="plugins.importexport.csv.tabs.standardize"}">
			<div style="background: #f3f6f9; border-left: 4px solid #006798; padding: 1rem 1.25rem; margin-bottom: 1.5rem; border-radius: 2px; font-size: 0.875rem; line-height: 1.6; color: #333;">
				<h2 style="margin: 0 0 0.5rem; font-size: 1rem;">{translate key="plugins.importexport.csv.standardize.help.title"}</h2>
				<p style="margin: 0 0 0.5rem;">{translate key="plugins.importexport.csv.standardize.help"}</p>
				<p style="margin: 0;">{translate key="plugins.importexport.csv.standardize.help.result"}</p>
			</div>

			<div id="csvStandardizeResults" aria-live="polite"></div>

			<pkp-form
				v-bind="components.{$smarty.const.FORM_CSV_STANDARDIZE}"
				@set="set"
			></pkp-form>
		</tab>
		<tab id="import" label="{translate key="common.import"}">
			<div style="background: #f3f6f9; border-left: 4px solid #006798; padding: 1rem 1.25rem; margin-bottom: 0.75rem; border-radius: 2px; font-size: 0.875rem; line-height: 1.6; color: #333;">
				<h2 style="margin: 0 0 0.5rem; font-size: 1rem;">{translate key="plugins.importexport.csv.form.importType.issues"}</h2>
				<p style="margin: 0 0 0.5rem;">{translate key="plugins.importexport.csv.form.zipHelp"}</p>
				<p style="margin: 0;">{translate key="plugins.importexport.csv.form.examplesHelp"}</p>
			</div>
			<div style="background: #f3f6f9; border-left: 4px solid #006798; padding: 1rem 1.25rem; margin-bottom: 1.5rem; border-radius: 2px; font-size: 0.875rem; line-height: 1.6; color: #333;">
				<h2 style="margin: 0 0 0.5rem; font-size: 1rem;">{translate key="plugins.importexport.csv.form.importType.users"}</h2>
				<p style="margin: 0 0 0.5rem;">{translate key="plugins.importexport.csv.form.userImportHelp"}</p>
				<p style="margin: 0;">{translate key="plugins.importexport.csv.form.usersExamplesHelp"}</p>
			</div>

			<pkp-form
				v-bind="components.{$smarty.const.FORM_CSV_IMPORT}"
				@set="set"
			/>
		</tab>
	</tabs>

	<script>
		window.csvImportPluginConfig = {$csvImportPluginConfig};
		window.csvStandardizePluginConfig = {$csvStandardizeConfig};
	</script>
{/block}
