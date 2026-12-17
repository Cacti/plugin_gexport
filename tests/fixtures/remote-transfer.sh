#!/bin/sh
set -eu

target=
for last; do
	source=$target
	target=$last
done

test -n "$source"
ls -ld "$(dirname "$source")/.." > "$GEXPORT_TRANSFER_MODE_FILE"
exec cp -Rp "$source" "$GEXPORT_TRANSFER_REMOTE_ROOT/"
