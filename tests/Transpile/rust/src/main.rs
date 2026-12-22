// The same as check.py, for the crate regex.
use serde_json::{json, Value};
use std::io::BufRead;

fn main() {
    let path = std::env::args().nth(1).expect("a file");
    let file = std::io::BufReader::new(std::fs::File::open(path).expect("the file"));
    for line in file.lines() {
        let case: Value = serde_json::from_str(&line.expect("a line")).expect("JSON");
        let pattern = case["pattern"].as_str().expect("a pattern");
        let regex = match regex::Regex::new(pattern) {
            Ok(regex) => regex,
            Err(error) => {
                println!("{}", json!({"pcre": case["pcre"], "pattern": pattern, "error": error.to_string()}));
                continue;
            }
        };
        let subjects = case["subjects"].as_array().expect("subjects");
        let expected = case["expected"].as_array().expect("expected");
        for (subject, expected) in subjects.iter().zip(expected) {
            let found = match regex.captures(subject.as_str().expect("a subject")) {
                None => Value::Null,
                Some(captures) => captures.iter().map(|group| group.map_or(Value::Null, |group| json!([group.start(), group.end()]))).collect(),
            };
            if found.is_null() != expected.is_null() || case["whole"] == json!(true) && found != *expected {
                println!("{}", json!({"pcre": case["pcre"], "pattern": pattern, "subject": subject, "expected": expected, "found": found}));
                break;
            }
        }
    }
}
