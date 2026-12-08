#!/usr/bin/env bash

set -eu

cd "$(dirname "$0")"
cp composer.json composer-local-protocol.json
cp composer.lock composer-local-protocol.lock

export COMPOSER=composer-local-protocol.json
composer config repositories.bedrock-protocol path ../BedrockProtocol
composer config repositories.bedrock-data path ../BedrockData
composer config repositories.nethernet path ../NetherNet
composer update vapebw/bedrock-protocol vapebw/bedrock-data amber-pm/nethernet --no-interaction

