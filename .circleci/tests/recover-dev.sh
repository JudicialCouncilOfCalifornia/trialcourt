#!/bin/bash
# Exercise the real deploy and reset scripts with file-only Git and fake Drush.
set -euo pipefail

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp"/{bin,.ssh,.circleci,scripts}
cp -R .circleci/scripts "$tmp/.circleci/"
cp scripts/_artifact.gitignore "$tmp/scripts/"
cd "$tmp"
export HOME="$tmp" PATH="$tmp/bin:$PATH" GIT_ALLOW_PROTOCOL=file GIT_CONFIG_NOSYSTEM=1
export CIRCLE_BRANCH=feature/pantheon-dev-recovery GIT_EMAIL=test@example.invalid
export RECOVERY_SITES=humboldt,yuba,sierra,sanbenito,santabarbara,sonoma,stanislaus

export TEST_GIT
TEST_GIT=$(command -v git)
cat > bin/git <<'SH'
#!/bin/bash
"$TEST_GIT" "$@" || exit $?
# Simulate a disconnect after the remote accepted the branch update.
if [[ $1 == push && ${DISCONNECT:-} == true ]]; then exit 1; fi
SH
cat > bin/drush <<'SH'
#!/bin/bash
echo "$*" >> "$HOME/drush.log"
SH
cat > bin/composer <<'SH'
#!/bin/bash
[[ $* == "-n artifact-sync" ]] || exit 1
printf '%s' "${BUILD:-new}" > data/artifact/code
SH
cat > bin/sleep <<'SH'
#!/bin/bash
if [[ $1 == 90 ]]; then echo wait >> "$HOME/push.log"; else /bin/sleep 0.1; fi
SH
chmod +x bin/*

git init -q -b master seed
cp scripts/_artifact.gitignore seed/.gitignore
git -C seed add .gitignore
git -C seed -c user.name=Test -c user.email="$GIT_EMAIL" commit -qm initial
git clone -q --bare seed remote.git

recover() {
  bash .circleci/scripts/recover-dev.sh "$@"
}

reject() {
  if recover "$@" 2>/dev/null; then
    echo "Expected rejection for $CIRCLE_BRANCH / $RECOVERY_SITES / $*" >&2
    exit 1
  fi
}

recover --check
CIRCLE_BRANCH=master reject humboldt
RECOVERY_SITES='' reject --check
RECOVERY_SITES=humboldt,unknown reject humboldt
RECOVERY_SITES=humboldt,humboldt reject --check
RECOVERY_SITES=humboldt reject sierra
RECOVERY_SITES=../humboldt reject --check
echo 'LIVE=true' >> .circleci/scripts/project-yuba.sh
reject humboldt
[[ ! -e drush.log && ! -e data ]]

export RECOVERY_SITES=humboldt,sonoma
# A reset-only job must never even clone the artifact.
recover sonoma
[[ ! -e data ]]
source .circleci/scripts/project-humboldt.sh
git config --global url."$tmp/remote.git".insteadOf "ssh://codeserver.dev.${UUID}@codeserver.dev.${UUID}.drush.in:2222/~/repository.git"
recover humboldt
recover humboldt
[[ $(git -C remote.git rev-list --count master) == 2 ]]
[[ $(git -C remote.git show master:code) == new ]]
[[ -z $(git -C remote.git tag) && $(cat push.log) == wait ]]

# No reset until the next successful attempt, even if the push landed.
export BUILD=updated
DISCONNECT=true reject humboldt
[[ $(git -C remote.git show master:code) == updated ]]
recover humboldt
[[ $(git -C remote.git rev-list --count master) == 3 ]]
for site in sonoma humboldt humboldt humboldt; do
  for command in cr 'updb -y' 'cim -y' 'fra --bundle=jcc_tc2 -y' cr; do
    echo "@$site.dev $command"
  done
done > expected.log
diff -u expected.log drush.log
