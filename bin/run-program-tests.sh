#!/usr/bin/env bash

# Synopsis:
# Test bin/run-program.sh by running the program in program-tests/maze with a
# stand-in for the caller on the other end of the two named pipes.

# Output:
# One line per test, and the differences for each test that fails.

# Example:
# ./bin/run-program-tests.sh

set -uo pipefail

program_dir="$(realpath program-tests/maze)"
# bin/run-program.sh sends this line before the program starts.
launched=$'@launched\ttests.results_per_test\ttests.task_ids\tprograms.stdout\tprograms.structured_errors\n'
exit_code=0

# Runs the program, answers each call with the next argument (or "ok" once
# they run out), and compares the calls, the output and the exit code.
# If main is set, it replaces the program's main.php.
function check {
  local name="${1}" expected_calls="${2}" expected_output="${3}" expected_exit_code="${4}"
  shift 4
  local work_dir line calls="" output actual_exit_code
  work_dir="$(mktemp -d)"
  mkfifo "${work_dir}/calls" "${work_dir}/replies"
  cp -R "${program_dir}" "${work_dir}/program"
  if [[ -n "${main:-}" ]]; then
    printf '%s' "${main}" > "${work_dir}/program/main.php"
  fi

  INTEROP_CALLS="${work_dir}/calls" INTEROP_REPLIES="${work_dir}/replies" \
    bin/run-program.sh "${work_dir}/program" > "${work_dir}/output" 2>&1 &
  local pid=$!

  exec 4<> "${work_dir}/replies" 3< "${work_dir}/calls"
  while IFS= read -r line <&3; do
    calls+="${line}"$'\n'
    [[ "${line}" == @* ]] && continue
    printf '%b\n' "${1:-ok}" >&4
    shift || true
  done
  exec 3<&- 4>&-

  wait "${pid}"
  actual_exit_code=$?
  output="$(sed "s|${work_dir}/program/||g" "${work_dir}/output")"

  if [[ "${calls}" == "${expected_calls}" && "${output}" == "${expected_output}" && "${actual_exit_code}" == "${expected_exit_code}" ]]; then
    echo "${name}: passed"
  else
    echo "${name}: failed"
    diff <(printf '%s' "${expected_calls}") <(printf '%s' "${calls}")
    diff <(echo "${expected_output}") <(echo "${output}")
    echo "exit code: expected ${expected_exit_code}, got ${actual_exit_code}"
    exit_code=1
  fi
}

check "calls carry their lines and replies reach the program" \
  "${launched}"$'program_started\t5\nmove\t7\ncan_move\t8\nturn_left\t9\n' "finished" 3 \
  'ok' 'ok' 'ok\ttrue' 'ok'

check "a false reply takes the other branch" \
  "${launched}"$'program_started\t5\nmove\t7\ncan_move\t8\nturn_right\t11\n' "finished" 3 \
  'ok' 'ok' 'ok\tfalse' 'ok'

check "an error reply stops the program with exit code 1" \
  "${launched}"$'program_started\t5\nmove\t7\n' "" 1 \
  'ok' 'error\tYou walked into a wall'

check "a done reply stops the program with exit code 0" \
  "${launched}"$'program_started\t5\nmove\t7\n' "" 0 \
  'ok' 'done'

main=$'<?php\n\nrequire_once __DIR__ . \'/maze.php\';\n\nmove();\nif (canMove() {\n    move();\n}\n' check "a syntax error is sent as data" \
  "${launched}"$'@error_raised\tsyntax\t6\tParseError\tsyntax error, unexpected token "{"\tfile\tmain.php\traw\tPHP Fatal error:  Uncaught ParseError: syntax error, unexpected token "{" in main.php:6\\nStack trace:\\n#0 {main}\\n  thrown in main.php on line 6\n' \
  $'PHP Fatal error:  Uncaught ParseError: syntax error, unexpected token "{" in main.php:6\nStack trace:\n#0 {main}\n  thrown in main.php on line 6' 255

main=$'<?php\n\nrequire_once __DIR__ . \'/maze.php\';\n\nfunction stepsLeft(int $walls): int\n{\n    return intdiv(10, $walls);\n}\n\nfunction walk(): int\n{\n    move();\n    return stepsLeft(0);\n}\n\nwalk();\n' check "an exception is sent with the places in main.php that led to it" \
  "${launched}"$'program_started\t3\nmove\t12\n@error_raised\truntime\t7\tDivisionByZeroError\tDivision by zero\tfile\tmain.php\traw\tPHP Fatal error:  Uncaught DivisionByZeroError: Division by zero in main.php:7\\nStack trace:\\n#0 main.php(7): intdiv()\\n#1 main.php(13): stepsLeft()\\n#2 main.php(16): walk()\\n#3 {main}\\n  thrown in main.php on line 7\n@error_frame_added\t7\tmain.php\tstepsLeft\n@error_frame_added\t13\tmain.php\twalk\n@error_frame_added\t16\tmain.php\t\n' \
  $'PHP Fatal error:  Uncaught DivisionByZeroError: Division by zero in main.php:7\nStack trace:\n#0 main.php(7): intdiv()\n#1 main.php(13): stepsLeft()\n#2 main.php(16): walk()\n#3 {main}\n  thrown in main.php on line 7' 255

main=$'<?php\n\nfunction walk() {}\nfunction walk() {}\n' check "a fatal error that isn't an exception is sent as data" \
  "${launched}"$'@error_raised\tsyntax\t4\tFatal error\tCannot redeclare function walk() (previously declared in main.php:3)\tfile\tmain.php\traw\tPHP Fatal error:  Cannot redeclare function walk() (previously declared in main.php:3) in main.php on line 4\n' \
  $'PHP Fatal error:  Cannot redeclare function walk() (previously declared in main.php:3) in main.php on line 4' 255

main=$'<?php\n\nthrow new Exception("a\\tb\\nc\\\\d");\n' check "a field with a tab or a new line is escaped" \
  "${launched}"$'@error_raised\truntime\t3\tException\ta\\tb\\nc\\\\d\tfile\tmain.php\traw\tPHP Fatal error:  Uncaught Exception: a\\tb\\nc\\\\d in main.php:3\\nStack trace:\\n#0 {main}\\n  thrown in main.php on line 3\n@error_frame_added\t3\tmain.php\t\n' \
  $'PHP Fatal error:  Uncaught Exception: a\tb\nc\\d in main.php:3\nStack trace:\n#0 {main}\n  thrown in main.php on line 3' 255

exit ${exit_code}
