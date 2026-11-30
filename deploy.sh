#!/bin/sh
# Deploy tracked application files to a remote host with rsync over ssh.
#
# Usage: deploy.sh <ssh-target> <remote-dir> [--go]
#
#   ssh-target  user@host, as you would give to ssh (or a Host alias from ~/.ssh/config)
#   remote-dir  destination directory; relative paths are relative to the remote home
#   --go        actually deploy; without it, only a dry run is performed
#               (the flag may appear anywhere in the argument list)
#
# Example:
#   deploy.sh me@example.com example.com/feeds          # dry run
#   deploy.sh me@example.com example.com/feeds --go     # deploy
#
# Only files tracked by git and matching DEPLOY_PATHSPECS are sent, so runtime
# data (logs/, per-user directories, config.php) is never touched.
set -eu

BRANCH=release/activity-feeds
DEPLOY_PATHSPECS="*.php *.css favicon.ico .htaccess"
EXCLUDE_PATHSPECS=":!:config.php.sample"

usage() {
    sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

go=0
SSH_TARGET=
REMOTE_DIR=
for arg in "$@"; do
    case $arg in
        --go) go=1 ;;
        -h|--help) usage ;;
        -*) echo "Unknown option: $arg" >&2; usage ;;
        *)
            if [ -z "$SSH_TARGET" ]; then
                SSH_TARGET=$arg
            elif [ -z "$REMOTE_DIR" ]; then
                REMOTE_DIR=$arg
            else
                echo "Too many arguments: $arg" >&2; usage
            fi
            ;;
    esac
done
[ -n "$SSH_TARGET" ] && [ -n "$REMOTE_DIR" ] || usage

# Keep the remote path shell-safe; it is interpolated into a remote command.
case $REMOTE_DIR in
    *[!A-Za-z0-9._/~-]*) echo "remote-dir contains unsupported characters: $REMOTE_DIR" >&2; exit 2 ;;
esac
REMOTE_DIR=${REMOTE_DIR%/}

cd "$(dirname "$0")"

current=$(git branch --show-current)
if [ "$current" != "$BRANCH" ]; then
    echo "Refusing to deploy: on '$current', expected '$BRANCH'." >&2
    exit 1
fi
if [ -n "$(git status --porcelain)" ]; then
    echo "Warning: working tree has uncommitted changes; deploying the on-disk files anyway."
fi

fileList=$(mktemp)
trap 'rm -f "$fileList"' EXIT
# shellcheck disable=SC2086  # intentional word splitting of the pathspec lists
git ls-files -- $DEPLOY_PATHSPECS $EXCLUDE_PATHSPECS > "$fileList"

commit=$(git rev-parse --short HEAD)
echo "Deploying $commit to $SSH_TARGET:$REMOTE_DIR/ ($(wc -l < "$fileList") files)"

if [ "$go" -ne 1 ]; then
    echo "Dry run; pass --go to deploy."
    rsync -avzc --dry-run --files-from="$fileList" ./ "$SSH_TARGET:$REMOTE_DIR/"
    exit 0
fi

rsync -avzc --files-from="$fileList" ./ "$SSH_TARGET:$REMOTE_DIR/"
echo "$commit" | ssh "$SSH_TARGET" "cat > '$REMOTE_DIR/.deployed-version'"
echo "Deployed $commit."
