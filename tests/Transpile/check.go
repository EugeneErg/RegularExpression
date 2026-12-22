// The same as check.py, for Go's regexp.
package main

import (
	"bufio"
	"encoding/json"
	"fmt"
	"os"
	"reflect"
	"regexp"
)

type testCase struct {
	Pcre     string     `json:"pcre"`
	Pattern  string     `json:"pattern"`
	Whole    bool       `json:"whole"`
	Subjects []string   `json:"subjects"`
	Expected [][]*[]int `json:"expected"`
}

func main() {
	file, err := os.Open(os.Args[1])
	if err != nil {
		panic(err)
	}
	reader := bufio.NewReader(file)
	for {
		line, err := reader.ReadBytes('\n')
		if err != nil {
			break
		}
		var c testCase
		if err := json.Unmarshal(line, &c); err != nil {
			panic(err)
		}
		regex, err := regexp.Compile(c.Pattern)
		if err != nil {
			out, _ := json.Marshal(map[string]any{"pcre": c.Pcre, "pattern": c.Pattern, "error": err.Error()})
			fmt.Println(string(out))
			continue
		}
		for i, subject := range c.Subjects {
			var found []*[]int
			if spans := regex.FindStringSubmatchIndex(subject); spans != nil {
				for g := 0; g < len(spans); g += 2 {
					if spans[g] < 0 {
						found = append(found, nil)
					} else {
						found = append(found, &[]int{spans[g], spans[g+1]})
					}
				}
			}
			if (found == nil) != (c.Expected[i] == nil) || c.Whole && !reflect.DeepEqual(found, c.Expected[i]) {
				out, _ := json.Marshal(map[string]any{"pcre": c.Pcre, "pattern": c.Pattern, "subject": subject, "expected": c.Expected[i], "found": found})
				fmt.Println(string(out))
				break
			}
		}
	}
}
