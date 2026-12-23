#!/usr/bin/env bash
set -euo pipefail

mode="${1:-}"
if [[ "$mode" == "--verify-only" ]]; then
    shard_index=""
    shard_count="${2:-}"
else
    shard_index="${1:-}"
    shard_count="${2:-}"
fi

if ! [[ "$shard_count" =~ ^[1-9][0-9]*$ ]]; then
    echo "A positive shard count is required." >&2
    exit 2
fi

if [[ "$mode" != "--verify-only" ]] && ! [[ "$shard_index" =~ ^[0-9]+$ ]] ; then
    echo "A non-negative shard index is required." >&2
    exit 2
fi

if [[ "$mode" != "--verify-only" ]] && (( shard_index >= shard_count )); then
    echo "Shard index must be smaller than shard count." >&2
    exit 2
fi

mapfile -t all_tests < <(
    find tests/Unit tests/Feature -type f -name '*Test.php' -printf '%s\t%p\n' |
        LC_ALL=C sort -rn -k1,1 |
        cut -f2-
)

if (( ${#all_tests[@]} == 0 )); then
    echo "No PHPUnit test files found in the configured Unit and Feature suites." >&2
    exit 1
fi

declare -A assigned=()
declare -a shard_counts=()
for ((shard = 0; shard < shard_count; shard++)); do
    shard_counts[$shard]=0
done

for ((index = 0; index < ${#all_tests[@]}; index++)); do
    shard=$((index % shard_count))
    file="${all_tests[$index]}"
    if [[ -n "${assigned[$file]+x}" ]]; then
        echo "Duplicate test file in shard plan: $file" >&2
        exit 1
    fi
    assigned["$file"]="$shard"
    shard_counts[$shard]=$((shard_counts[$shard] + 1))
done

if (( ${#assigned[@]} != ${#all_tests[@]} )); then
    echo "Shard plan does not cover every PHPUnit test file exactly once." >&2
    exit 1
fi

for ((shard = 0; shard < shard_count; shard++)); do
    if (( shard_counts[$shard] == 0 )); then
        echo "Runtime test shard $shard is empty." >&2
        exit 1
    fi
done

if [[ "$mode" == "--verify-only" ]]; then
    printf 'Verified %d PHPUnit files across %d non-empty shards: ' "${#all_tests[@]}" "$shard_count"
    printf '%s ' "${shard_counts[@]}"
    printf '\n'
    exit 0
fi

shard_files=()
for ((index = 0; index < ${#all_tests[@]}; index++)); do
    if (( index % shard_count == shard_index )); then
        shard_files+=("${all_tests[$index]}")
    fi
done

mapfile -t shard_files < <(printf '%s\n' "${shard_files[@]}" | LC_ALL=C sort)

printf 'Running runtime shard %d/%d: %d of %d PHPUnit files.\n' \
    "$((shard_index + 1))" "$shard_count" "${#shard_files[@]}" "${#all_tests[@]}"

vendor/bin/phpunit --debug --fail-on-warning "${shard_files[@]}"
