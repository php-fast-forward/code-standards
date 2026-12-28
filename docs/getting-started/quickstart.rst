First check and explicit fix
============================

Run a read-only check at the Git checkout root after installation.
The built-in preset requires no configuration file.

.. code-block:: console

   vendor/bin/code-standards check --all

Exit 0 means the selection passed or contained no eligible files. If a file
was missed, check ``git ls-files`` and the project's ``.gitignore`` rules.
The tool reads tracked working-tree files, including local edits. It skips
untracked files. To see file counts, use ``check --all --format=json``.

For a nonzero exit, read the diagnostic first. Correct syntax errors before
formatting. If Git rejects the project directory, run from the checkout root
or pass its absolute path with ``--directory``. See the
`command guide <../usage/commands.rst>`__ for selection and exit codes.

Apply formatting only after reviewing the findings and checking local edits.
This changes source without committing, pushing or updating dependencies.

.. code-block:: console

   vendor/bin/code-standards fix --all
   git diff
   vendor/bin/code-standards check --all

Inspect the diff even if the command failed. An earlier batch may have changed
files. Each successful batch is checked again. Remaining violations produce a
nonzero exit and may require another explicitly requested pass.
