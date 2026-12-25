# Bundled modules

Each folder is a module that ships **inside** the platform build and is licensed through the TUC Now
marketplace (https://tucnow.in). `module.json` declares it; `ModuleRegistry` discovers it.

The five manifests here are currently *declared only* ("status": "declared"): their PHP code still lives in
`app/` (accounting, banking, purchases, audit log) and moves into `Modules/<Name>/` in MOD-4.
Licence gating already applies through the `module:<slug>` route middleware.

`PublicApi` is the first module whose code lives entirely here (provider, routes, migrations, models); see
docs/enterprise-platform/15-public-api.md.

See docs/modules/05-kernel-implementation.md.
