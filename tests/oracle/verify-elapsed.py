"""Independent exact-integer oracle for the public RetryExecutor report."""
import json
import math
from pathlib import Path
import random
import struct
import subprocess

ROOT = Path(__file__).resolve().parents[2]
LIMIT = 2**63
SCALE = 1_000_000
rng = random.Random(20261210)
values = [0, 1, SCALE - 1, SCALE, SCALE + 1, 2**53 - 1, 2**53, LIMIT - 1]
values += [rng.randrange(LIMIT) for _ in range(1500)]
floats = [0.0, 0.125, 999999.9999999999, float(LIMIT), float(LIMIT * SCALE)]
# Uniform binary64 significands across the normal representable report range.
for exponent in range(-10, 87):
    for _ in range(32):
        floats.append(math.ldexp(1.0 + rng.random(), exponent))
# Include predecessor/successor at millisecond, limb, and report boundaries.
for quotient in [1, 2**21, 2**32, 2**40, 2**53, LIMIT - 1, LIMIT]:
    boundary = float(quotient * SCALE)
    floats.extend([math.nextafter(boundary, 0.0), boundary, math.nextafter(boundary, math.inf)])
for _ in range(2000):
    boundary = float(rng.randrange(1, LIMIT) * SCALE)
    floats.extend([math.nextafter(boundary, 0.0), boundary])
vectors = [["int", str(x)] for x in values] + [["float", struct.pack(">d", x).hex()] for x in floats]
expected = []
for number in [*values, *floats]:
    # int(float) uses the exact represented binary64 value, then Python
    # arbitrary-precision integer division supplies an independent floor.
    quotient = int(number) // SCALE
    expected.append("overflow" if quotient >= LIMIT else str(quotient))
result = subprocess.run(
    ["php", str(ROOT / "tests/oracle/elapsed-driver.php")],
    cwd=ROOT, input=json.dumps(vectors), text=True, capture_output=True, check=True, timeout=30,
)
if result.stderr:
    raise SystemExit(result.stderr)
actual = json.loads(result.stdout)
if len(actual) != len(expected):
    raise SystemExit(f"Wrong vector count: {len(actual)} != {len(expected)}")
for index, (observed, wanted) in enumerate(zip(actual, expected)):
    if observed != wanted:
        raise SystemExit(f"Elapsed mismatch {vectors[index]}: {observed} != {wanted}")
print(f"PASS {len(vectors)} exact elapsed-report vectors (including overflow)")
