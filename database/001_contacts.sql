CREATE TABLE contacts (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    request_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    email VARCHAR(254) NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A simulated delivery references the message without copying personal data.
CREATE TABLE mail_previews (
    contact_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE submission_limits (
    client_key BINARY(32) NOT NULL,
    minute_slot BIGINT UNSIGNED NOT NULL,
    used TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (client_key, minute_slot),
    INDEX (minute_slot)
) ENGINE=InnoDB;
