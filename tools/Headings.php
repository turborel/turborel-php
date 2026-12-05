<?php

declare(strict_types=1);

namespace Turborel\Tools;

/**
 * The headings a test may cite (RULES.md D6, R-TRACE-2), as Turborel's
 * manual prints them, its pages' titles among them: `[PROTOCOL Frames]`
 * cites doc/client/05-protocol.md, and `[CLIENT Pipelines]`
 * doc/client/03-library.md or 04-library-connections.md, copied at the
 * Turborel commit CONFORMANCE.md names, 6ed0dbdf. A heading the manual
 * changes is changed here in the same commit.
 */
final class Headings
{
    /** The headings of doc/client/05-protocol.md, its title first, in its order. */
    public const array PROTOCOL = [
        'The Native Protocol', 'Frames', 'Compressed frames', 'Values and fields', 'Data types', 'Values',
        'JSON values', 'Composite fields', 'The tail', 'Opening a connection', 'A refusal before Hello', 'A refusal not to be retried', 'Mechanisms', 'Capabilities', 'The end of a connection',
        'Requests', "Hello 'H'", "Answer 'A'", "Query 'Q'", "Prepare 'P'", "Execute 'E'",
        "Fetch 'F'", "Close 'C'", "Deallocate 'D'", "Lob 'L'", "Cancel 'Z'", "Terminate 'X'",
        "Describe 'Y'", "Ping 'G'", "Reset 'W'", "ChangeUser 'U'", "CopyIn 'I'", "CopyData 'J'", "CopyColumns 'O'",
        "CopyEnd 'N'", "Debug 'V'", 'Replies', "Challenge 'C'", "Ready 'R'", "Prepared 'P'", 'Parameter modes',
        "Description 'D'", 'Declared types', "Rows 'B'", "Suspended 'S'", "Complete 'K'", "Error 'E'",
        "Lob 'L'", "Notice 'N'", "Status 'T'", "Pong 'G'", "Debugged 'V'", "Event 'W'", 'Conversations', 'Errors and notices',
        'Sample frames', 'A worked example',
    ];

    /** The headings of doc/client/03-library.md, then 04-library-connections.md, each its title first. */
    public const array CLIENT = [
        'The Client Library', 'Connecting', 'Timeouts', 'Running statements', 'Prepared statements', 'Large objects',
        'XML values', 'UUIDs', 'Importing', 'What a connection asks for', 'What the server tells',
        'Controlling the session', 'Debugging routines', 'Copying and exporting', 'The SQL-agent',
        'Connection Settings, Pipelines and Pools', 'Connecting by settings', 'Where settings come from', 'The connection URI',
        'The service file', 'The password file', 'Several servers', 'TLS by mode', 'Versions and key exchange',
        'A certificate held in memory', 'What the certificate says', 'Replacing credentials', 'Pipelines',
        'Pools', 'The SCRAM key cache', 'Transactions over ranges',
    ];
}
