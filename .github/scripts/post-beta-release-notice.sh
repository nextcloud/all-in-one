#!/bin/bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

# Posts a "released with <version> Beta" comment in all issues closed as completed and all merged pull requests of the
# milestone that is named like the tag of the latest beta release (e.g. v15.1.0), and in all discussions linked from
# their descriptions. Pull requests labeled "dependencies" are skipped. Items that already have the comment are
# skipped, so the script can safely be run again.
#
# Needs the GitHub CLI (gh), authenticated with a token that can comment on issues, pull requests and discussions.
# Set DRY_RUN=1 to only print what would be commented.
#
# Example: DRY_RUN=1 ./.github/scripts/post-beta-release-notice.sh

set -eu -o pipefail

REPO="${GITHUB_REPOSITORY:-nextcloud/all-in-one}"

VERSION="$(gh api "repos/$REPO/releases?per_page=100" \
    --jq '[.[] | select(.prerelease and (.draft | not) and ((.name // "") | endswith(" Beta")))][0].tag_name // empty')"
if [ -z "$VERSION" ]; then
    echo "No beta release found." >&2
    exit 1
fi
echo "Latest beta release: $VERSION"

if [ -t 0 ]; then
    read -r -p "Continue? [y/N] " ANSWER
    if [ "$ANSWER" != y ] && [ "$ANSWER" != Y ]; then
        echo "Aborted."
        exit 1
    fi
fi

MILESTONE="$(gh api --paginate "repos/$REPO/milestones?state=all&per_page=100" \
    --jq ".[] | select(.title == \"$VERSION\") | .number")"
if [ -z "$MILESTONE" ]; then
    echo "No milestone named $VERSION found." >&2
    exit 1
fi

BODY="This is now released with $VERSION Beta. Testing and feedback is welcome! See https://github.com/nextcloud/all-in-one#how-to-switch-the-channel"

# The issues endpoint also returns pull requests; those were closed successfully if they were merged.
# The last column lists the numbers of the discussions linked from the description.
ITEMS="$(gh api --paginate "repos/$REPO/issues?milestone=$MILESTONE&state=closed&per_page=100" \
    --jq '.[] | select(.state_reason == "completed" or .pull_request.merged_at != null)
        | select(.pull_request == null or (any(.labels[]; .name == "dependencies") | not))
        | [.number, .html_url, .title,
           ([(.body // "") | scan("github\\.com/'"$REPO"'/discussions/([0-9]+)"; "i")[0]] | join(" "))] | @tsv')"
if [ -z "$ITEMS" ]; then
    echo "No completed issues or merged pull requests found in milestone $VERSION." >&2
    exit 1
fi

DISCUSSIONS=""
FAILED=0
while IFS=$'\t' read -r NUMBER URL TITLE LINKED_DISCUSSIONS; do
    DISCUSSIONS="$DISCUSSIONS $LINKED_DISCUSSIONS"
    ITEM="#$NUMBER $TITLE ($URL)"
    if ! COMMENTS="$(gh api --paginate "repos/$REPO/issues/$NUMBER/comments?per_page=100" --jq '.[].body')"; then
        echo "Failed to read comments, skipping: $ITEM" >&2
        FAILED=1
    elif grep -qxF "$BODY" <<< "$COMMENTS"; then
        echo "Already commented, skipping: $ITEM"
    elif [ "${DRY_RUN:-}" = 1 ]; then
        echo "Would comment on: $ITEM"
    elif gh api --silent "repos/$REPO/issues/$NUMBER/comments" -f body="$BODY"; then
        echo "Commented on: $ITEM"
    else
        echo "Failed to comment on: $ITEM" >&2
        FAILED=1
    fi
done <<< "$ITEMS"

# Discussions are only reachable via GraphQL. The first output line is the discussion's node ID, followed by the
# bodies of its comments.
for NUMBER in $(echo "$DISCUSSIONS" | tr ' ' '\n' | sort -nu); do
    ITEM="discussion #$NUMBER (https://github.com/$REPO/discussions/$NUMBER)"
    # shellcheck disable=SC2016 # $owner, $name, $number, $endCursor, $id and $body are GraphQL variables, not shell variables.
    if ! DISCUSSION="$(gh api graphql --paginate -f owner="${REPO%/*}" -f name="${REPO#*/}" -F number="$NUMBER" -f query='
        query($owner: String!, $name: String!, $number: Int!, $endCursor: String) {
            repository(owner: $owner, name: $name) {
                discussion(number: $number) {
                    id
                    comments(first: 100, after: $endCursor) {
                        nodes { body }
                        pageInfo { hasNextPage endCursor }
                    }
                }
            }
        }' --jq '.data.repository.discussion | .id, .comments.nodes[].body')"; then
        echo "Failed to read comments, skipping: $ITEM" >&2
        FAILED=1
    elif grep -qxF "$BODY" <<< "$DISCUSSION"; then
        echo "Already commented, skipping: $ITEM"
    elif [ "${DRY_RUN:-}" = 1 ]; then
        echo "Would comment on: $ITEM"
    elif gh api graphql --silent -f id="$(head -n 1 <<< "$DISCUSSION")" -f body="$BODY" -f query='
            mutation($id: ID!, $body: String!) {
                addDiscussionComment(input: {discussionId: $id, body: $body}) { clientMutationId }
            }'; then
        echo "Commented on: $ITEM"
    else
        echo "Failed to comment on: $ITEM" >&2
        FAILED=1
    fi
done

exit "$FAILED"
