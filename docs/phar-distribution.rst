Compiled distribution
=====================

Consumers install Code Standards through Composer and execute
``vendor/bin/code-standards``. The package points directly at the ready
``dist/code-standards`` PHAR; no consumer build or installer hook runs.
Even on ``dev-main``, Composer runs the last committed executable. It can lag
behind source until the version PR merges. Contributors run current source
through ``php bin/code-standards`` after installing development dependencies.

CI build
--------

CI installs the official Box 4.7.1 PHAR through ``setup-php``. Box is not a
Composer dependency of this project or its consumers. Developers do not need to
install it or commit a rebuilt executable manually.

On a push or manual dispatch to ``main``, Changelog calls Quality with
``prepare-release`` enabled. Before opening or updating the version PR,
Quality builds once with PHP 8.3 and tests the same artifact on PHP 8.3,
8.4 and 8.5. A direct Quality dispatch runs only source and Twig checks.

Quality exports the qualified artifact ID. A separate job checks out the
same ``main`` SHA, stages the artifact as data and calls Changelog's
existing Version Action with the same immutable ``base-ref``. The native writer
includes the selected executable, history and fragment removals in one signed
commit and version PR. An advanced main is refused; a different unqualified
base cannot silently replace the validated commit. No compiler or project PHP
runs with the writer token. The artifact is not rebuilt in the writer.
Version writers share native concurrency without cancelling in-flight writes.
A qualification already superseded by another main is skipped before staging;
native preflight still refuses a later advance during the transaction.

Preparation, exact-head feedback and publication share
``generated-files: '["dist/code-standards"]'``. This native policy binds the
artifact digest and executable mode to the owned version transaction. The new
exclusive ``changelog/version-phar`` branch starts this policy without adopting
the older recovery branch under a different settings fingerprint.

``scripts/phar/prepare.php`` has one purpose: prepare a disposable Composer
runtime from the existing lock. Tool libraries live in ``require-dev`` alongside
contributor tools, so their runtime roots must be selected explicitly from
``extra.phar.runtime-packages``. Composer resolves that closed set of locked
package records with plugins and scripts disabled. The checkout manifests,
installed vendor and consumer dependency graph are unchanged.

To run the PHAR suite locally, install the locked development dependencies
first. Use PHP 8.3 and Box 4.7.1. Create the temporary build directory in the
same shell as the test command. In Actions the runner already supplies it.

.. code-block:: sh

   RUNNER_TEMP="$(mktemp -d "${TMPDIR:-/tmp}/standards-build.XXXXXX")"

Run these commands from the checkout root. Keep the directory until the
consumer tests finish.

.. code-block:: console

   php scripts/phar/prepare.php "$RUNNER_TEMP/standards-runtime"
   box validate "$RUNNER_TEMP/standards-runtime/box.json"
   box compile --no-parallel --sort-compiled-files --config="$RUNNER_TEMP/standards-runtime/box.json"
   box verify "$RUNNER_TEMP/standards-runtime/dist/code-standards"

``box.json`` owns assembly, GZ compression, SHA-256 signature, executable mode
and a fixed archive timestamp. Composer metadata, complete resources and
licenses are retained. The prepared autoloader is preserved. No PHP compactor
or namespace rewriting is enabled, so copied templates and configuration APIs
keep their original contents. Box omits ``vendor/povils/phpmnd/demo.gif``
because PHPMND uses that image only in its documentation.

GZ requires ext-zlib. The other platform requirements are declared in
``composer.json``; PHP-only portability is not claimed. The native Composer
platform check remains enabled. A SHA-256 PHAR signature checks integrity; it
is not publisher authentication.

Runtime and consumer configuration
----------------------------------

Some bundled engines use physical entrypoints, realpath and subprocesses.
``scripts/phar/stub.php`` therefore extracts the runtime into a private 0700
system-temporary directory and removes it at normal shutdown. Abrupt termination
can leave it behind. The consumer CWD and configuration paths are preserved.
Default ECS caches stay inside this disposable runtime; explicit native cache
overrides remain authoritative. This is process separation, not a namespace
sandbox.

The default preset does not discover ``ecs.php`` or load the consumer autoloader
implicitly. Select project configuration explicitly:

.. code-block:: console

   vendor/bin/code-standards check --all --config=ecs.php

That PHP configuration can explicitly require its own ``vendor/autoload.php``
and register project or development-package rules through the native ECS API.
Those rules must match the bundled engine APIs. Composer's development install
loads project ``autoload`` and ``autoload-dev`` mappings; ``--no-dev`` intentionally
omits development mappings/packages. See :doc:`api/configuration`.

Pull request checks
-------------------

PR checks never build the PHAR or push an automatic update. Every PR runs
source and Twig checks on PHP 8.3, 8.4 and 8.5. The final ``compiled`` job
requires the source matrix to pass and rejects unexpected failures or skips.

* Ordinary PRs must leave ``dist/`` unchanged. They skip PHAR runtime tests.
* The managed ``changelog/version-phar`` PR must use the current ``main``
  commit as its base. CI checks the committed executable's mode and digest
  against the qualified build evidence for that exact base SHA. If the base
  advances or the evidence expires, prepare the version again on ``main``.
  CI runs the consumer suite on the verified PR executable on all three PHP
  versions. A new head requires a new check.

The PHPUnit consumer suite exercises disposable local, global and source
installs, resource preservation, check/fix, Rector, magic numbers, consumer
rules, working directory and cache cleanup.

Changelog feedback verifies ownership and generated files for the returned
PR number and head SHA. Runs triggered by ``GITHUB_TOKEN`` may need approval.
Review the changes, approve pending checks and verify the final head's
Quality results and required reviews before merging.

Publication
-----------

Changelog verifies the approved and merged trees before publication. The
version commit includes the PHAR, so Packagist's GitHub archive contains the
ready executable. The build creates no tag or release. Confirm publication
separately on Packagist.

``.gitattributes`` preserves the PHAR, Composer manifests, license and entire
``resources/`` tree, including skills and templates. Source and contributor
scripts/tests/configuration are excluded from dist archives. Executable reusable
workflows remain under ``.github/workflows``; copyable callers stay in resources.
``--prefer-source`` also includes development source but still runs the ready
binary. Source is maintained once; bundled library bytes and outer resources
are not deduplicated.
