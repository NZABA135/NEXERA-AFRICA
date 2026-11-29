NEXERA AFRICA - uploads folder
==============================

User-uploaded images (products, listings).

  - The PHP runtime user needs write access to this folder.
  - PHP execution is blocked inside uploads (.htaccess) - keep it.
  - Recommended mode: 775 with owner = the PHP user.

This file is safe to delete, but keeping it guarantees the folder
survives package extraction on every unzip tool.
