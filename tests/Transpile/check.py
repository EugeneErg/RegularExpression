# Reads cases from the file named first, one JSON object a line: {pcre, pattern, whole, subjects, expected},
# where expected holds the spans of the groups in bytes, or null; prints the first subject of each that differs.
import json
import re
import sys
import warnings

warnings.simplefilter('error')

with open(sys.argv[1], encoding='utf-8') as file:
    lines = file.readlines()

for line in lines:
    case = json.loads(line)
    try:
        regex = re.compile(case['pattern'])
    except Exception as error:
        print(json.dumps({'pcre': case['pcre'], 'pattern': case['pattern'][:300], 'error': str(error)}))
        continue
    for subject, expected in zip(case['subjects'], case['expected']):
        match = regex.search(subject)
        found = None
        if match is not None:
            places = [0]
            for character in subject:
                places.append(places[-1] + len(character.encode()))
            found = [None if start < 0 else [places[start], places[end]] for start, end in match.regs]
        if (found is None) != (expected is None) or case['whole'] and found != expected:
            print(json.dumps({'pcre': case['pcre'], 'pattern': case['pattern'][:300], 'subject': subject, 'expected': expected, 'found': found}))
            break
