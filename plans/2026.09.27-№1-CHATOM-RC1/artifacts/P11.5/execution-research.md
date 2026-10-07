Execution research, 2026-10-07. Tool: web search.

Queries: GitHub Actions pull_request head SHA, boolean workflow_dispatch inputs, service containers; actionlint Docker file arguments.

Primary sources: https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows ; https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax ; https://github.com/rhysd/actionlint/blob/main/docs/usage.md

Application: checkout the PR head SHA explicitly (the default checkout is the synthetic merge); interpolate revisions through step environment variables; validate the two workflow paths with the official actionlint Docker image. Existing repository action major versions are preserved.

Captured response:

```text
actionlint/docs/usage.md at main · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/blob/main/docs/usage.md)
citeturn0search0 [wordlim: 200] Crawled: 6 days ago; If you prefer Docker image to running a downloaded executable, using actionlint Docker image is another option. ... To check a file with actionlint in a Docker container, pass the file content via stdin and use `-` argument: ...       - repo: https://github.com/rhysd/actionlint ... The package automatically detects a `workflows` directory, executes the `actionlint` command on any detected GitHub Actions files within the directory, and reports returned information in the code editor display tab while editing workflow files.

# Usage

This document describes how to use actionlint.

## `actionlint` command

With no argument, actionlint finds all workflow files in the current repository and checks them.
    
    actionlint

When paths to YAML workflow files are given as arguments, actionlint checks them.
    
    actionlint path/to/workflow1.yaml path/to/workflow2.yaml

When `-` argument is given, actionlint reads inputs from stdin and checks it as workflow source.
    
    cat path/to/workflow.yaml | actionlint -

To know all flags and options, see an output of `actionlint -h` or the online command manual.

### Ignore some errors

To ignore some errors, `-ignore` option offers to filter errors by messages using regular expression. The option is repeatable. The regular expression syntax is the same as RE2.
    
    actionlint -ignore 'label ".+" is unknown' -ignore '".+" is potentially untrusted'

`-shellcheck` and `-pyflakes` specifies file paths of executables. Setting empty string to them disables `shellcheck` and `pyflakes` rules. ## Docker image

Official Docker image is available. The image contains `actionlint` executable and all dependencies (shellcheck and pyflakes).

Available tags are:

  * `actionlint:latest`: Latest stable version of actionlint. This image is recommended.
  * `actionlint:{version}`: Specific version of actionlint. (e.g. `actionlint:1.7.12`)

Just run the image with `docker run`:
    
    docker run --rm rhysd/actionlint:latest -version

To check all workflows in your repository, mount your repository's root directory as a volume and run actionlint in the mounted directory. When you are at a root directory of your repository:
    
    docker run --rm -v $(pwd):/repo --workdir /repo rhysd/actionlint:latest -color

To check a file with actionlint in a Docker container, pass the file content via stdin and use `-` argument:
    
    cat /path/to/workflow.yml | docker run --rm -i rhysd/actionlint:latest -color -

Or mount the workflows directory and pass the paths as arguments:
--------------------------------------------------------------------------------
actionlint/docs/checks.md at main · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/blob/main/docs/checks.md)
citeturn0search1 [wordlim: 200] Crawled: 2 weeks ago;     test.yaml:11:15: tag of Docker action should not be empty: "docker://image" [action] ...     `test.yaml:8:15: description is required in metadata of "My action" action at "/Users/rhysd/.go/src/github.com/rhysd/actionlint/.github/actions/my-invalid-action/action.yml" [action] ... For example, JavaScript action defines a script file path for entrypoint at `main:`. ... Currently, it is not supported to specify `action.yml` directly via command line arguments.
      |
    8 |       - uses: ./.github/actions/my-invalid-action
      |               ^~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~
    `

All actions require a metadata file `action.yml` or `action.yaml`. The syntax is defined in the official document.

actionlint checks metadata files used in workflows and reports errors when they are not following the syntax.

  * `name:`, `description:`, `runs:` sections are required
  * Runner name at `using:` is one of `composite`, `docker`, `node20`
  * Keys under `runs:` section are correct. Required/Valid keys are different depending on the type of action; Docker action or Composite action or JavaScript action (e.g. `image:` is required for Docker action).
  * Files specified in some keys under `runs` are existing. For example, JavaScript action defines a script file path for entrypoint at `main:`.
  * Icon name at `icon:` in `branding:` section is correct. Supported icon names are listed in the official document.
  * Icon color at `color:` in `branding:` section is correct. Supported icon colors are white, yellow, blue, green, orange, red, purple, or gray-dark.

actionlint checks action metadata files which are used by workflows. Currently, it is not supported to specify `action.yml` directly via command line arguments.

Note that `steps` in Composite action's metadata is not checked at this point. It will be supported in the future.

--------------------------------------------------------------------------------
actionlint/man/actionlint.1.ronn at main · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/blob/main/man/actionlint.1.ronn)
citeturn0search2 [wordlim: 200] Crawled: 3 weeks ago; To check specific workflow files, pass the file paths as arguments: ... How to use `actionlint` command locally or on GitHub Actions, the online playground, an official Docker image, and integrations with reviewdog, Problem Matchers, super-linter, pre-commit. ... https://github.com/rhysd/actionlint/blob/main/scripts/download-actionlint.bash
--------------------------------------------------------------------------------
GitHub - rhysd/actionlint: :octocat: Static checker for GitHub Actions workflow files · GitHub (https://github.com/rhysd/actionlint/)
citeturn0search3 [wordlim: 200] Crawled: 2 weeks ago;     go install github.com/rhysd/actionlint/cmd/actionlint@latest ...   * Usage: How to use `actionlint` command locally or on GitHub Actions, the online playground, an official Docker image, and integrations with reviewdog, Problem Matchers, super-linter, pre-commit, VS Code.
--------------------------------------------------------------------------------
Events that trigger workflows - GitHub Docs (https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows?scid=7013o000002CceTAAS)
citeturn0search4 [wordlim: 200] Crawled: 3 weeks ago; Because `actions/checkout` uses `GITHUB_REF` by default, it checks out the merge branch. ... To test only the head branch commits without simulating a merge, check out the head branch using `github.event.pull_request.head.sha` in your workflow.
--------------------------------------------------------------------------------
actionlint/docs/install.md at main · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/blob/main/docs/install.md)
citeturn0search5 [wordlim: 200] Crawled: 2 weeks ago;     brew tap "rhysd/actionlint" "https://github.com/rhysd/actionlint" ... When you need to install specific version of actionlint, please give the version to the 1st command line argument. ... See the usage document to know how to install and use an official actionlint Docker image.
--------------------------------------------------------------------------------
actionlint/.pre-commit-hooks.yaml at main · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/blob/main/.pre-commit-hooks.yaml)
citeturn0search6 [wordlim: 200] Crawled: 2 months ago; description: Runs actionlint Docker image to lint GitHub Actions workflow files ... entry: docker.io/rhysd/actionlint:1.7.12
--------------------------------------------------------------------------------
Workflow syntax for GitHub Actions - GitHub Docs (https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax)
citeturn0search7 [wordlim: 200] Crawled: yesterday; For example, for a workflow triggered by a `push` or `pull_request` event, it is set as the commit message or the title of the pull request. ... When using the `merge_group` event, you can configure a workflow to run only for merge groups that target specific branches. ... It references an action stored in the same repository as the workflow or action that is currently running, and resolves to that repository at the running commit (the same SHA as the running workflow or action). ...           - uses: $/.github/actions/hello-world-action ...             uses: actions/checkout@v6
--------------------------------------------------------------------------------
Releases · rhysd/actionlint · GitHub (https://github.com/rhysd/actionlint/releases)
citeturn0search8 [wordlim: 200] Crawled: 5 days ago;   * actionlint_1.7.12_checksums.txt ... The `ignore` configuration is a list of regular expressions to match error messages (similar to the `-ignore` command line option). ...           # This pattern matches any YAML file under the '.github/workflows/' directory. ...               # Ignore the specific error from shellcheck ...               - 'the runner of ".+" action is too old to run on GitHub Actions'
--------------------------------------------------------------------------------
Workflow syntax for GitHub Actions - GitHub Docs (https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax?027eb526_page=2)
citeturn0search9 [wordlim: 200] Crawled: 3 weeks ago;         if: github.repository == 'octo-org/octo-repo-prod' ...           - uses: actions/checkout@v6 ...       workflow_dispatch: ...   * Using the commit SHA of a released action version is the safest for stability and security. ... Review the action's README file to determine the inputs required.
--------------------------------------------------------------------------------
rhysd/actionlint - Docker Image (https://hub.docker.com/r/rhysd/actionlint/tags)
citeturn0search10 [wordlim: 200] Crawled: 3 weeks ago; Static checker for GitHub Actions workflow files. https://github.com/rhysd/actionlint ...     `docker pull rhysd/actionlint:latest`
--------------------------------------------------------------------------------
rhysd/actionlint - Docker Image (https://hub.docker.com/r/rhysd/actionlint)
citeturn0search11 [wordlim: 200] Crawled: last month; See the document for usage of this image: https://github.com/rhysd/actionlint/blob/main/docs/usage.md#docker⁠
--------------------------------------------------------------------------------
DevOps Shack  |  GitHub Actions Documentation  —  devopsshack.com (https://media.licdn.com/dms/document/media/v2/D561FAQEvqfcT03MkEA/feedshare-document-pdf-analyzed/B56Z04RY9CK0AY-/0/1774765577457?e=1777507200&t=aVUwiyLPbJDTUwWo-bZf5u630yCNS0ao1eLXOBnOyss&v=beta)
citeturn0search12 [wordlim: 200] Published: 5 months ago; | 'Error: Cannot connect to the Docker daemon' | Docker not available on runner. ... go install github.com/rhysd/actionlint/cmd/actionlint@latest  # Go ... # Lint a specific file
--------------------------------------------------------------------------------
GitHub Actions Cheat Sheet (https://github.github.com/actions-cheat-sheet/actions-cheat-sheet.pdf)
citeturn0search13 [wordlim: 200] Published: 6.6 years ago; GitHub Actions are automated processes allowing you to build, test, package, release, or deploy any code project on GitHub, but you can also use them to automate any step of your workflow: merging pull requests, assigning labels, triaging issues to name a few. ...         uses: actions/checkout@master ...     services: ... Several environment variables are available by default (GITHUB_SHA, GITHUB_REF, GITHUB_EVENT_NAME, HOME, GITHUB_EVENT_PATH...) as well as a secret, GITHUB_TOKEN, which you can leverage for API calls or git commands through the secrets context. ... - When using the push and pull_request events, branches and tags allow to select or exclude (with the !
--------------------------------------------------------------------------------
Learning GitHub Actions (https://public.jdstone1.com/books_and_magazines/Computer_Books/DevOps/Learning_GitHub_Actions.pdf)
citeturn0search14 [wordlim: 200] Published: 3.1 years ago;             curl --request POST \            --url https://api.github.com/repos/${{ github.repository }}/issues \ ...         title: "Automated workflow failure issue for commit ${{ github.sha }}" ... The workflow_dispatch trigger allows you to run the workflow via the Actions tab, via the GitHub CLI, or via a REST API call.
--------------------------------------------------------------------------------
Workflow dispatch (https://githubsatellite.com/assets/presentations/Workflow.dispatch.Automation.for.the.past.present.and.future2.9.pdf)
citeturn0search15 [wordlim: 200] GitHub Actions workflow page for “create review app” (create-review-app.yml). ... On the right is a “Run workflow” dropdown/button that opens a panel titled “Use workflow from” with “Branch: main” dropdown, a required text field labeled “Link to the pull request in oss/mono repo *”, another text field labeled “Commit SHA (default will be the latest commit in PR)”, and a green “Run workflow” button.
--------------------------------------------------------------------------------
GitHub Actions Cheat Sheet (https://github.github.io/actions-cheat-sheet/actions-cheat-sheet.pdf)
citeturn0search16 [wordlim: 200] Published: 6.6 years ago; You can use an action defined in the same repository as the workflow, a public repository elsewhere on GitHub, or in a published Docker container image. ... Instead of running an existing action, a command line program can be run using the operating system’s shell. ... A specific shell can be selected with the `shell` attribute. ... An artifact is a file or collection of files produced during a workflow run that can be stored and shared between jobs in a workflow run. ... Find Actions on GitHub Marketplace at github.com/marketplace
--------------------------------------------------------------------------------
Continuous integration and delivery for DevOps (https://itbooks.ir/assets/files/books/programming/scripting-and-automation/github-actions-in-action.pdf)
citeturn0search17 [wordlim: 200] Published: 11 months ago; You can also trigger the workflow using the GitHub CLI, either by name, ID, or file- ... You can configure custom input arguments for a manual workflow start. ... the type string, boolean, or choice. ... Listing 3.3  Custom inputs for the workflow_dispatch trigger
--------------------------------------------------------------------------------
GitHub Actions: The Impact on the Pull Request Process (https://arxiv.org/abs/2206.14118)
citeturn0academia18 [wordlim: 200] Published: 4.3 years ago; Title: GitHub Actions: The Impact on the Pull Request Process
--------------------------------------------------------------------------------
how to determine if a workflow was triggered by a workflow dispatch event in GitHub Actions (https://www.reddit.com/r/github/comments/110zma5)
citeturn0reddit19 [wordlim: 200] Published: 3.6 years ago;             uses: actions/checkout@master ...                 echo "CLI_VERSION_SEM_VAR=${{ github.event.inputs.version_input }}" >> $GITHUB_ENV ...         if: env.GITHUB_EVENT_NAME == 'workflow_dispatch'
--------------------------------------------------------------------------------
Workflow can’t find .yaml file IDS docker build (https://www.reddit.com/r/github/comments/175qtrf)
citeturn0reddit20 [wordlim: 200] Published: 3.0 years ago; Crawled: 3.0 years ago; I am having issues getting a workflow to pull a file from my repo that the docker image requires to build. ... To get files from your repo, use the checkout action. ...     So after setting the WORKDIR in the Dockerfile, if you do "COPY . . ", it will copy everything from the current working dirctory of your Github runner (where you checked out your repo)) into the current working directory of the Docker image you're building (which you specified in the previous command with WORKDIR).
--------------------------------------------------------------------------------
Running tests inside containers inside github actions runner. (https://www.reddit.com/r/docker/comments/lg4kwk)
citeturn0reddit21 [wordlim: 200] Published: 5.7 years ago; I need some guidelines, I habe two choises or maybe more that I don't know, first option is I install all dependencies and copy all the files into container and from workflow only run npm test command (using node), second option is only copy files into container and run dependency installation, test execution from workflow. ... Other thing that im confused about is how do I clean containers after running tests in workflow, I know github cleans everything after workkflow ends but I need to clean containers when i test workflow locally. ... And if I dont use -d on docker compose docker build my images and never exits from them and my wokflow never advances to next step.
--------------------------------------------------------------------------------
How Do Software Developers Use GitHub Actions to Automate Their Workflows? (https://arxiv.org/abs/2103.12224)
citeturn0academia22 [wordlim: 200] Published: 5.5 years ago; Our findings also indicate that the adoption of GitHub Actions increases the number of monthly rejected pull requests and decreases the monthly number of commits on merged pull requests.

```
