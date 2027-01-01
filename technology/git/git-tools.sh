# shellcheck shell=bash
## Git Tools
# Last update: 2026-10-29


# Start Bash (Unix Shell)
[ -z "${BASH}" ] && exec bash


# Settings
git_hostname="github.com"
git_account="roboes"
git_repository="tools"
git_branch="main"
# git_branch="18.0"
local_repository="${git_repository}"


# GitHub account to commit with
gh auth switch --user "${git_account}"
gh auth setup-git


# Set working directory
if grep -qi microsoft /proc/version; then
    cd "/mnt/c/Users/${USER}/Documents/Documents/Projects"
else
    cd "${HOME}/Documents/Documents/Projects"
fi


# Clone repository if directory does not exist
if [ ! -d "${local_repository}" ]; then
    git clone --branch "${git_branch}" "https://${git_hostname}/${git_account}/${git_repository}.git" "${local_repository}"
fi

# Set working directory
cd "${local_repository}"


# Switch to the target branch (create it locally if it doesn't exist)
git switch "${git_branch}" 2>/dev/null || git switch --create "${git_branch}"


# Configure commit identity for this repository only (before making commits)
read -r git_user_id git_user_login <<< "$(gh api user --jq '"\(.id) \(.login)"')"
git config user.name "${git_user_login}"
git config user.email "${git_user_id}+${git_user_login}@users.noreply.github.com"

git config user.name
git config user.email


# Download .pre-commit-config.yaml file
curl --location --output "./.pre-commit-config.yaml" "https://raw.githubusercontent.com/roboes/tools/main/technology/git/pre-commit/.pre-commit-config.yaml"

# Download pre-commit-workflow.yaml
mkdir -p "./.github/workflows"
curl --location --output "./.github/workflows/pre-commit-workflow.yaml" "https://raw.githubusercontent.com/roboes/tools/main/technology/git/pre-commit/pre-commit-workflow.yaml"

pre-commit autoupdate
pre-commit install-hooks
pre-commit gc

if [ "${git_repository}" == "tools" ]; then
    cp "./.pre-commit-config.yaml" "./technology/git/pre-commit/.pre-commit-config.yaml"
fi


## AI characters
git grep -Ilz '' -- . ':!*wordpress-test-search-term.php' | xargs -0 -r perl -CSD -i -pe '
  s/[\x{2018}\x{2019}\x{201A}]/\x27/g;
  s/[\x{201C}\x{201D}\x{201E}]/"/g;
  s/[\x{2013}\x{2014}]/-/g;
  s/\x{2026}/.../g;
  s/[\x{00A0}\x{202F}]/ /g;
  s/[\x{200B}\x{2060}\x{202A}-\x{202E}\x{2066}-\x{2069}]//g;
'

## PHP
find . -type f -name "*.php" | grep -q . && php-cs-fixer fix . --rules=@PSR12 --using-cache=no --no-interaction

## XML
find . -type f -name "*.xml" -exec xmllint --format --output {} {} \;

## codespell
codespell . --ignore-words-list=alle,als,bootup,datas,deine,dokument,doubleclick,fo,ges,ist,itens,nax,oder,produkt,referers,ressource,ser,sie,tage,termine # The --ignore-words-list argument has a bug where it needs to be lowercase, see: https://github.com/codespell-project/codespell/issues/1390

## pre-commit
git add -N .
pre-commit run --all-files


# Copy the git diff output to the clipboard
# git diff | xclip -selection clipboard


## Git push

# Add all files from the working directory to the staging area
git add --all

# Create a snapshot of all staged changes
if ! git diff --cached --quiet; then
    git commit --message="Update"
fi

# Change git remote repository URL
git remote set-url origin "https://${git_hostname}/${git_account}/${git_repository}.git"

# Write commits to remote repository
git push --force-with-lease origin "${git_branch}"



# git add --all
# git commit --amend --no-edit
# git push --force origin "${git_branch}"



## Squash commit history - https://stackoverflow.com/a/56878987/9195104

read -r -p "Squash commit history (one commit per day) and force push? [Y/n] " confirm
if [ "${confirm}" = "Y" ]; then
    # Count of commits
    git rev-list --count HEAD

    # Create a temporary file to store commits to keep
    export TOKEEP="$(mktemp)"

    # Extracts the timestamps of the commits to keep (the last of the day)
    DATE=
    for time in $(git log --date=raw --pretty=format:%cd|cut -d\  -f1); do
       CDATE=$(date -d "@${time}" +%Y%m%d) # Per day
       # CDATE=$(date -d "@${time}" +%Y%m) # Per month
       if [ "${DATE}" != "${CDATE}" ] ; then
           echo "@${time}" >> "${TOKEEP}"
           DATE=${CDATE}
       fi
    done

    # Scan the repository keeping only selected commits
    git filter-branch --force --commit-filter '
        if grep -q ${GIT_COMMITTER_DATE% *} ${TOKEEP} ; then
            git commit-tree "$@"
        else
            skip_commit "$@"
        fi' HEAD

    # Remove the temporary file
    rm --force "${TOKEEP}"

    # Repository force update
    git push --force-with-lease origin "${git_branch}"

    # New count of commits
    git rev-list --count HEAD
fi
