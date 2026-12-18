// Reads cases from the file named first: {ecma, flags, subjects} per line, and prints for each, as a JSON
// line, whether RegExp takes the pattern and what RegExp.prototype.test() says of each subject.
import { readFileSync } from 'node:fs';

for (const line of readFileSync(process.argv[2], 'utf8').split('\n')) {
  if (line === '') continue;
  const c = JSON.parse(line);
  let regex;
  try {
    regex = new RegExp(c.ecma, c.flags);
  } catch (error) {
    console.log(JSON.stringify({ valid: false, error: error.message }));
    continue;
  }
  console.log(JSON.stringify({ valid: true, results: c.subjects.map((subject) => (regex.test(subject) ? 1 : 0)) }));
}
