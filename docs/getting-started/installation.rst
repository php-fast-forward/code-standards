Installation and compatibility
==============================

Install the development tool at the root of a Git checkout. You need Composer,
PHP ^8.3 and the extensions in the package manifest, including Phar and zlib.
Native XML magic-number reports also need DOM. The executing PHP parses selected
sources, so choose a runtime compatible with your project.

.. code-block:: console

   composer require --dev fast-forward/code-standards
   composer show fast-forward/code-standards
   vendor/bin/code-standards list

Version 0.11.0 introduced the ready executable. Composer's binary proxy targets
``dist/code-standards`` directly, so consumers run no build and resolve no
internal tool libraries. Confirm the installed version and available commands
before following the `first check <quickstart.rst>`__. If the proxy is missing,
check whether the installation omitted development dependencies and inspect
``composer config bin-dir --absolute`` for a custom binary directory.

Optional Composer scripts may invoke ``code-standards check --all`` and
``code-standards fix --all``. The latter requires explicit formatting authority.
Global use installs with ``composer global require fast-forward/code-standards``;
find its executable directory with ``composer global config bin-dir --absolute``.

Use an actual published version when adopting this distribution contract.
A source merge, draft PR or GitHub workflow channel does not prove a ready
Packagist distribution exists. See `PHAR distribution <../phar-distribution.rst>`__.
``--prefer-source`` includes source files alongside the committed executable;
both Composer routes execute the ready binary without a consumer build.

Contributors retain the separate source entrypoint:

.. code-block:: console

   composer install --no-plugins --no-scripts
   php bin/code-standards help

Bundled libraries live in ``require-dev``. CI prepares locked runtime roots in
a disposable directory and compiles with Box; contributors do not need Box.
The build never consumes Code Standards itself. Workflow tests additionally
need Bash and jq. The contributor graph
and compiled executable are tested on PHP 8.3, 8.4 and 8.5.
