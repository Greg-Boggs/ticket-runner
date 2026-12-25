-- What the last look at t3 and gh found. The pages show it, and it keeps Go off while something is wrong.
CREATE TABLE ready (
    looked_at INTEGER NOT NULL,
    found TEXT
);
INSERT INTO ready (looked_at, found) VALUES (0, NULL);
