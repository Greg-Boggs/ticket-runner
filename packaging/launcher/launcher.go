// Package launcher makes the FrankenPHP program behave as "ticket-runner <command>".
package launcher

import (
	"os"
	"strings"

	"app.local/launcher/early"
	"github.com/dunglas/frankenphp"
)

// This runs after the app is unpacked, because it imports frankenphp.
func init() {
	if early.HadBefore {
		os.Setenv("TMPDIR", early.Before)
	} else {
		os.Unsetenv("TMPDIR")
	}
	// The build runs "version" on the new program, to see that it starts.
	if frankenphp.EmbeddedAppPath == "" || os.Getenv("TICKET_RUNNER_BUILDING") != "" {
		return
	}
	// These may be set for another Symfony project on this computer.
	os.Setenv("APP_ENV", "prod")
	os.Setenv("APP_DEBUG", "0")

	args := os.Args[1:]
	if len(args) > 0 && (args[0] == "php-server" || args[0] == "php-cli") {
		return
	}
	start := []string{os.Args[0], "php-cli"}
	// The app starts its own scripts with the path of the script, as it would with PHP.
	if len(args) == 0 || !strings.HasPrefix(args[0], frankenphp.EmbeddedAppPath+"/") {
		start = append(start, frankenphp.EmbeddedAppPath+"/bin/console")
	}
	os.Args = append(start, args...)
}
