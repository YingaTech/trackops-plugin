# TrackOps plugin

Front-end pieces a railway's own website embeds, each talking to the TrackOps public API. Every
piece lives in its own folder and stands alone.

## Releases and updates

Versions are the release date: `2026.12.14`, then `2026.12.14.2` for a second release that day. Set it in both
places in `trackops/trackops.php`, commit, then publish a GitHub release tagged with that version. The Release
workflow checks the tag matches, lints, and attaches `trackops.zip` and `trackops.json`.

Sites check `releases/latest/download/trackops.json` about twice a day and update themselves (automatic updates
start on; an admin can turn them off). Publish as a pre-release to keep it from sites while you try it by hand.
