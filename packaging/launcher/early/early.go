// Package early chooses where the app is unpacked.
//
// FrankenPHP unpacks the app in its own init(), into the temporary folder. Systems clean that folder while the app is
// still running, so this points it to the user's cache folder first. Go starts packages that are ready in the order of
// their import paths. This one needs only "os" and has a path that sorts first, so it runs before FrankenPHP.
// Do not import anything else here. The smoke test checks where the app was unpacked.
package early

import "os"

// Before is the TMPDIR of the user, and HadBefore tells if there was one.
var Before, HadBefore = os.LookupEnv("TMPDIR")

func init() {
	cache, err := os.UserCacheDir()
	if err != nil {
		return
	}
	folder := cache + "/ticket-runner"
	if os.MkdirAll(folder, 0o700) == nil {
		os.Setenv("TMPDIR", folder)
	}
}
