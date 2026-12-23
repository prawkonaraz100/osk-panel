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

mapfile -t test_entries < <(
    find tests/Unit tests/Feature -type f -name '*Test.php' -printf '%s\t%p\n' |
        LC_ALL=C sort -rn -k1,1
)

if (( ${#test_entries[@]} == 0 )); then
    echo "No PHPUnit test files found in the configured Unit and Feature suites." >&2
    exit 1
fi

declare -A assigned=()
declare -a all_tests=()
declare -a shard_counts=()
declare -a shard_sizes=()
for ((shard = 0; shard < shard_count; shard++)); do
    shard_counts[$shard]=0
    shard_sizes[$shard]=0
done

# Deterministic largest-first bin packing keeps large test files distributed
# across the available runners instead of allowing one shard to accumulate
# the slowest files by their position in a round-robin sequence.
for entry in "${test_entries[@]}"; do
    file_size="${entry%%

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
    file="${all_tests[$index]}"
    if [[ "${assigned[$file]}" == "$shard_index" ]]; then
        shard_files+=("$file")
    fi
done

mapfile -t shard_files < <(printf '%s\n' "${shard_files[@]}" | LC_ALL=C sort)

printf 'Running runtime shard %d/%d: %d of %d PHPUnit files.\n' \
    "$((shard_index + 1))" "$shard_count" "${#shard_files[@]}" "${#all_tests[@]}"

vendor/bin/phpunit --fail-on-warning "${shard_files[@]}"
\t'*}"
    file="${entry#*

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

vendor/bin/phpunit --fail-on-warning "${shard_files[@]}"
\t'}"
    shard=0
    for ((candidate = 1; candidate < shard_count; candidate++)); do
        if (( shard_sizes[candidate] < shard_sizes[shard] )); then
            shard=$candidate
        fi
    done

    if [[ -n "${assigned[$file]+x}" ]]; then
        echo "Duplicate test file in shard plan: $file" >&2
        exit 1
    fi

    all_tests+=("$file")
    assigned["$file"]="$shard"
    shard_counts[$shard]=$((shard_counts[$shard] + 1))
    shard_sizes[$shard]=$((shard_sizes[$shard] + file_size))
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

vendor/bin/phpunit --fail-on-warning "${shard_files[@]}"
