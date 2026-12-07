name: Test LF with Replit Nix Environment

on:
  workflow_dispatch:

permissions:
  contents: read

jobs:
  test-lf:
    runs-on: ubuntu-latest
    steps:
      - name: Checkout code
        uses: actions/checkout@v4

      - name: Install Nix (Same as Replit)
        uses: DeterminateSystems/nix-installer-action@main

      - name: Run LF script inside Nix php83
        run: |
          nix shell nixpkgs#php83 --command php lf_timeline_rss.php
