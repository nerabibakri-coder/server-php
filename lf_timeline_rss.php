name: Test LF with Nix PHP84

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

      - name: Install Nix
        uses: DeterminateSystems/nix-installer-action@main

      - name: Run LF script inside Nix php84
        run: |
          nix shell nixpkgs#php84 --command php lf_timeline_rss.php
