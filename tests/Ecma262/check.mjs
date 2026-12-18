// Reads cases from the file named first: {ecma, subjects, expected} per line, and prints the ones
// where RegExp(ecma, 'u').test() differs from what preg_match() said, as JSON lines.
import { readFileSync } from 'node:fs';

for (const line of readFileSync(process.argv[2], 'utf8').split('\n')) {
  if (line === '') continue;
  const c = JSON.parse(line);
  let regex;
  try {
    regex = new RegExp(c.ecma, 'u');
  } catch (error) {
    console.log(JSON.stringify({ pcre: c.pcre, ecma: c.ecma, error: error.message }));
    continue;
  }
  c.subjects.forEach((subject, index) => {
    const found = regex.test(subject) ? 1 : 0;
    if (found !== c.expected[index]) {
      console.log(JSON.stringify({ pcre: c.pcre, ecma: c.ecma, subject, pcreFound: c.expected[index], ecmaFound: found }));
    }
  });
}
