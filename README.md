# TrackOps plugin

Front-end pieces a railway's own website embeds, each talking to the TrackOps public API. Every
piece lives in its own folder and stands alone.

## Releases and updates

Every merge to `main` that changes `trackops/` is released automatically. The Release workflow gives it the
release date as its version (`2026.12.14`, then `2026.12.14.2` for a second release that day), writes that into
`trackops/trackops.php` in the zip, lints, and publishes a GitHub release with `trackops.zip`, `trackops.json` and
notes from the commit messages since the last release. It can also be run by hand from the Actions tab.

Sites check `releases/latest/download/trackops.json` about twice a day and update themselves (automatic updates
start on; an admin can turn them off). So `main` is what every site runs: try a change by hand from its branch
before merging. In git the version stays `9999.dev`, so a copy deployed from a branch never updates itself over
the top of what you're trying - nor ever again, so once you're done, install the latest release's `trackops.zip`
(Plugins > Add New > Upload) to put that site back on automatic updates.

Don't make or promote a release by hand: only the workflow attaches the files sites update from.
