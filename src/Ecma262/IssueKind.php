<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

/**
 * Why a construct has no ECMA-262 equivalent: stable codes to decide on. A minor release may add
 * cases, so a match over them needs a default.
 */
enum IssueKind: string
{
    /**
     * (?R), (?1), (?&name).
     */
    case Recursion = 'recursion';

    /**
     * (?(1)…|…).
     */
    case Conditional = 'conditional';

    /**
     * (*SKIP), (*PRUNE), (*COMMIT), (*ACCEPT), (*sr:…), (*napla:…) and the other (*…) constructs.
     */
    case BacktrackingVerb = 'backtracking-verb';

    /**
     * (*CRLF), (*ANYCRLF), (*ANY), (*CR), (*NUL), (*UCP), (*NOTEMPTY).
     */
    case StartOption = 'start-option';

    /**
     * (?C1).
     */
    case Callout = 'callout';

    /**
     * (?|…).
     */
    case BranchReset = 'branch-reset';

    /**
     * two groups of one name: the J modifier, (?J).
     */
    case DuplicateName = 'duplicate-name';

    /**
     * \1 under i.
     */
    case CaselessBackreference = 'backreference-caseless';

    /**
     * a backreference to a group that may not be set there: PCRE fails, ECMA-262 matches nothing.
     */
    case UnsetBackreference = 'backreference-unset';

    /**
     * an atomic group, a possessive repeat or a backreference inside a lookbehind, which ECMA-262 reads backwards.
     */
    case Lookbehind = 'lookbehind';

    /**
     * \G.
     */
    case MatchStart = 'match-start';

    /**
     * \K.
     */
    case Keep = 'keep';

    /**
     * \C.
     */
    case SingleByte = 'single-byte';

    /**
     * \X.
     */
    case Grapheme = 'grapheme';

    /**
     * \p{…} with no ECMA-262 equivalent.
     */
    case UnicodeProperty = 'unicode-property';

    /**
     * a byte above 0x7F in a pattern without u, written or escaped (\xFF).
     */
    case Bytes = 'bytes';

    /**
     * without u: what can take one byte of a character (., [^a], \W, \S, \D, \h, \v, \R …).
     */
    case ByteSemantics = 'byte-semantics';

    /**
     * to PCRE, without u or v: what takes one UTF-16 unit, half of a character beyond U+FFFF.
     */
    case CodeUnits = 'code-units';

    /**
     * to PCRE: octal escapes and other Annex B syntax of patterns without u.
     */
    case LegacySyntax = 'legacy-syntax';

    /**
     * to PCRE: a group name PCRE does not take (beyond ASCII, or longer than 32).
     */
    case GroupName = 'group-name';

    /**
     * to PCRE: nested classes, && and -- and \q{…} of the v flag.
     */
    case UnicodeSets = 'unicode-sets';

    /**
     * to PCRE: a backreference to a group in a repeat, which ECMA-262 clears at each round and PCRE keeps.
     */
    case RepeatedBackreference = 'backreference-repeated';

    /**
     * to PCRE: past a limit of PCRE, such as a repeat of more than 65 535 or a pattern too large to compile.
     */
    case Limit = 'limit';

    /**
     * (?a), (?aD), (?r) of PCRE2 10.43: \d, \w or letters under i held to ASCII in a part of the pattern.
     */
    case AsciiOption = 'ascii-option';

    /**
     * to Go and Rust: (?=…), (?!…), (?<=…), (?<!…).
     */
    case Lookaround = 'lookaround';

    /**
     * to Go and Rust: \1; to Python: one that is not to a group closed before it.
     */
    case Backreference = 'backreference';

    /**
     * to Go and Rust: an atomic group, a possessive repeat or \R that changes what matches.
     */
    case Atomic = 'atomic';

    /**
     * to Go and Rust: \b of Unicode words.
     */
    case WordBoundary = 'word-boundary';

    /**
     * to Go and Rust: ^ under m, or $ before a final line break, where only a lookaround says it.
     */
    case LineBoundary = 'line-boundary';

    /**
     * to Go and Rust: a repeat of what may match nothing, which they end elsewhere.
     */
    case EmptyRepeat = 'empty-repeat';
}
