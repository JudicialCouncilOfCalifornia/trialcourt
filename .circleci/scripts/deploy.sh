#!/bin/bash

set -e

DIR=$PWD

# Loop over files to find project- config files and deploy each.
# If this times out due to too many projects we may have to go back to calling
# this script multiple times from config.yml and passing the project name.
for name in "$@" ; do
  cd $DIR

  # Include project variables.
  . .circleci/scripts/project-${name}.sh

  # Leaving the old way here to roll back easily if loop method times out.
  # Remove the loop and name check condition, then call from config.yml
  # with multiple run steps passing project name like:
  # 'command: .circleci/scripts/deploy.sh slo'
  #
  # . .circleci/scripts/project-${1}.sh

  echo Deploying $SITE_CODE

  # Disable strict host checking so we can pull/push code.
  echo -e "Host codeserver.dev.${UUID}.drush.in\n\tStrictHostKeyChecking no\n" >> ~/.ssh/config

  # GIT url of the artifact repo.
  ARTIFACT_GIT=ssh://codeserver.dev.${UUID}@codeserver.dev.${UUID}.drush.in:2222/~/repository.git
  TIMESTAMP=$(date +'%y-%m-%dT%H:%m:%S')
  PANTHEON_ENV=$CIRCLE_BRANCH

  # Pantheon's master branch serves Dev. Only Live deployments need a tag.
  if [ "$CIRCLE_BRANCH" = "master" ] && [ "$LIVE" = false ]; then
    PANTHEON_ENV="dev"
  fi

  git config --global user.email "$GIT_EMAIL"
  git config --global user.name "JCC-Webdev"

  echo "\nClone artifact.\n"
  mkdir -p data
  # Remove existing artifact to start fresh.
  if [ -d data/artifact ] ; then
    rm -rf data/artifact
  fi
  cd data
  git clone $ARTIFACT_GIT artifact
  echo "\nCheckout $CIRCLE_BRANCH\n"
  cd artifact
  git fetch origin
  git checkout "$CIRCLE_BRANCH"
  git pull origin "$CIRCLE_BRANCH"
  echo "\nSync to artifact.\n"
  cd ../..
  composer -n artifact-sync
  # Make sure there's a gitignore file in the artifact.
  if [ ! -e data/artifact/.gitignore ]; then
    cp -n scripts/_artifact.gitignore data/artifact/.gitignore
  fi
  cd data/artifact
  git add .

  # A previous push may have succeeded even if the job lost its connection.
  # Only exit code 1 means there are staged changes. Propagate Git errors.
  diff_status=0
  git diff --cached --quiet || diff_status=$?
  if [ "$diff_status" -eq 0 ]; then
    echo "No changes for $SITE_CODE on $CIRCLE_BRANCH. Skipping commit and push so the reset job can run."
    continue
  elif [ "$diff_status" -ne 1 ]; then
    exit "$diff_status"
  fi

  git commit -m "Built assets. $TIMESTAMP"
  echo "\n@todo- Work out release taging.\n"

  # Tag for master.
  if [ $CIRCLE_BRANCH == 'master' ] && $LIVE ; then
    # For drush reset.
    PANTHEON_ENV=live

    # Get latest pantheon_live_ tag.
    git fetch origin --tags
    pantheon_prefix='pantheon_live_'
    pantheon_current=$(git tag -l --sort=v:refname $pantheon_prefix* | tail -1)
    if [ -z $pantheon_current ] ; then
      # No current tag so start with 1.
      pantheon_new=1
    else
      pantheon_id=${pantheon_current#${pantheon_prefix}}
      pantheon_new=$(($pantheon_id+1))
    fi
    echo
    echo "Tagging master branch for production (Live): $pantheon_prefix$pantheon_new"

    git tag -a $pantheon_prefix$pantheon_new -m "Tagging new pantheon live release."
  fi

  # Disable strict host checking so we can run drush on all envs.
  echo -e "Host appserver.${PANTHEON_ENV}.${UUID}.drush.in\n\tStrictHostKeyChecking no\n" >> ~/.ssh/config

  # Clear cache before code deployment
#  echo
#  echo Clearing Cache for $PANTHEON_ENV
#  drush @${SITE_CODE}.${PANTHEON_ENV} cr

  echo
  echo "Pushing $CIRCLE_BRANCH"
  if [ "$PANTHEON_ENV" = dev ]; then
    # Never update tags or overwrite a concurrent Dev deployment.
    git push --no-follow-tags origin HEAD:refs/heads/master
  else
    git push origin "$CIRCLE_BRANCH" -f --tags
  fi

  # Reset env.

  # Give pantheon a chance for code to sync first.
  # May need to adjust this value.

  WAIT=90
  echo
  echo "Waiting $WAIT seconds for code to sync on host."
  sleep $WAIT

  # echo
  # echo Clearing Cache for $PANTHEON_ENV
  # drush @${SITE_CODE}.${PANTHEON_ENV} cr

  # echo
  # echo Running Database Updates for $PANTHEON_ENV
  # drush @${SITE_CODE}.${PANTHEON_ENV} updb -y

  # echo
  # echo Importing Config for $PANTHEON_ENV
  # drush @${SITE_CODE}.${PANTHEON_ENV} cim -y

  # echo
  # echo Importing Features for $PANTHEON_ENV
  # drush @${SITE_CODE}.${PANTHEON_ENV} fra --bundle=jcc_tc2 -y

  # echo
  # echo Clearing Cache for $PANTHEON_ENV
  # drush @${SITE_CODE}.${PANTHEON_ENV} cr

done
