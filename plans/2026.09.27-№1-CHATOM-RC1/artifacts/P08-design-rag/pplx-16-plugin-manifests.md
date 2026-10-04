# pplx-16-plugin-manifests

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Shopware or Craft CMS or Statamic plugin manifest dependency declaration requires other plugins with version constraints, plugin compatibility constraint with core API version, topological sort activation, disable plugin keeps data
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

"Requirement","Shopware","Craft CMS","Statamic"
"Require another plugin with a version range","Yes. Put the other plugin's Composer package name and constraint in require; dependent plugin cannot be installed until Composer requirements are met.","Composer manages plugin packages and dependencies; no separate plugin-manifest dependency or activation-order mechanism established.","Addons are Composer packages; no separate addon-dependency activation-order mechanism established."
"Declare supported core/API versions","Yes, through a shopware/core Composer constraint.","Yes, through a craftcms/cms constraint; declare supported major versions explicitly.","Yes, through a statamic/cms Composer constraint."
"Topologically order install/activation","Composer resolves dependencies; the dependency guide does not promise automatic topological activation (deployment article describes topological sorting as a workflow step).","Not established.","Not established."
"Disable without deleting data","Deactivation disables integrations; uninstall may clean up data; keepUserData() must be respected.","Not established.","Not established."
