# Sass local in devMCP

The shared actions `sass.version` and `sass.build` use a fixed executable at `/opt/devmcp-tools/dart-sass/sass` on the **workspace host**. They do not invoke GitHub Actions. The host administrator must install a pinned Dart Sass release at that location; an absent compiler is reported as an error, not silently downloaded.

Each opted-in project contains a `sass.json` at its workspace root:

```json
{
  "schema_version": 1,
  "input": "scss/theme.scss",
  "output": "dist/bootstrap.min.css"
}
```

The source and output directories must exist. Paths are relative and bounded to the workspace, and the compiled file is atomically replaced only on success. The previous CSS remains untouched after Sass compilation errors.

New local projects provisioned by devMCP receive `sass.version`, `sass.prepare`, and `sass.build` by default. The update migration also grants these actions to already active local projects created through provisioning. Manually registered projects retain their existing grants.

`sass.prepare` validates the manifest before installing the declared Bootstrap dependencies with npm scripts disabled. `sass.version` checks the compiler independently of the manifest.

Current implementation: one-shot build and version reporting. Watch mode, automatic tool installation, theme registry and Cordova icon generation remain future work. This is intentionally a first increment.
