Integration and troubleshooting
===============================

GitHub Actions
--------------

Copy ``resources/workflows/code-standards.yml`` to the consumer's
``.github/workflows/`` directory. Review its ``@v0`` reference and inputs against
the selected release. See `automation and runner requirements <../automation.rst>`__
before choosing a self-hosted runner or enabling optional analysis.

The wrapper uses ``pull_request``, read-only contents access and hosted Ubuntu
by default. The reusable checks the exact consumer head and installs only the
tool's locked dependencies with plugins and scripts disabled. It accepts no
consumer secrets and never fixes files. Keep it off privileged events.

Agent skill consumption
-----------------------

The canonical consumer procedure is shipped at
``resources/skills/fast-forward-code-standards/SKILL.md`` and advertised through
Composer's ``extra.skills.source``. Consumers may explicitly choose
``llm/skills`` to discover and synchronize it. Installing this library does not
activate an agent skill or migrate consumer settings. A project's reviewed
skills configuration controls donors and destinations; no parallel installer is
provided by Code Standards.

Cache and overrides
-------------------

Source checkouts isolate ECS caches by checkout and policy fingerprint.
The `compiled runtime <../phar-distribution.rst>`__ removes its default cache
at normal shutdown. A native ``withCache()`` override applies last. If you
share a cache, coordinate invalidation and concurrent access.

Composition overrides belong at the Container boundary before first service
lookup. Use the published Container's provider contracts rather than a parallel
registry. The architecture source documents the locked adapter and lazy,
shared-service behavior. This package does not offer a custom DI DSL.

Local documentation build
-------------------------

The guides use reStructuredText and the Fast Forward phpDocumentor template.
Run the PHP DevTools documentation command from the project root, using an
externally provisioned DevTools installation and template:

.. code-block:: console

   /path/to/dev-tools/bin/dev-tools reports:docs \
       --source=docs \
       --target=/tmp/code-standards-docs \
       --cache-dir=/tmp/code-standards-phpdoc-cache \
       --template=/path/to/phpdoc-bootstrap-template

The native command renders the guides with phpDocumentor. API discovery can
report an empty documentation set because the PHAR package has no production
Composer autoload map. Check the rendered ``index.html``, guide links and
diagnostics. DevTools and the template are external documentation build tools.
Use dedicated writable output and cache directories.

This command builds local HTML. Hosting, coverage and application reports are
separate operations; it does not configure a deployment workflow.
