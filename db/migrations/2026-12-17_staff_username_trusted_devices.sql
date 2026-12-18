-- Non-admin login and trusted devices for the staff CMS.
--   1. Non-admin staff (store_manager, driver) sign in with a username and a 6-digit PIN, with no email.
--      The email stays required for admins (checked in controllers/cms-users.php); the column becomes optional.
--      Several NULL emails are allowed by the unique key. The PIN is stored in stf_PasswordHash like a password.
--   2. A device (a browser, recognised by a random cookie) must be approved once per user. Approval lasts
--      until a week passes without a login on it (checked in controllers/cms-security.php).
--   3. Each approval attempt is a challenge: a 6-digit code, emailed to the admin, or shown to the admins
--      in the CMS when a non-admin is signing in.
ALTER TABLE sec_staff_users
    MODIFY COLUMN stf_Email varchar(255) NULL COMMENT 'Login of admins. Optional for other roles',
    ADD COLUMN stf_Username varchar(30) NULL COMMENT 'Login of non-admins: lower case letters, numbers, dot, dash, underscore' AFTER stf_Email,
    ADD UNIQUE KEY idx_staff_users_Username (stf_Username);

CREATE TABLE sec_trusted_devices (
    tdv_ID            int          NOT NULL AUTO_INCREMENT,
    tdv_StaffID       int          NOT NULL,
    tdv_DeviceHash    varchar(64)  NOT NULL COMMENT 'SHA-256 of the device cookie. One browser can be trusted for several staff members',
    tdv_UserAgent     varchar(255) NULL,
    tdv_IpAddress     varchar(45)  NULL,
    tdv_DateLastLogin datetime     NOT NULL COMMENT 'Trust ends 7 days after this',
    tdv_DateRevoked   datetime     NULL,
    tdv_DateCreated   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tdv_DateUpdated   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tdv_ID),
    UNIQUE KEY idx_trusted_devices_StaffID_DeviceHash (tdv_StaffID, tdv_DeviceHash),
    KEY idx_trusted_devices_DeviceHash (tdv_DeviceHash)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sec_device_challenges (
    dch_ID           int          NOT NULL AUTO_INCREMENT,
    dch_StaffID      int          NOT NULL,
    dch_TokenHash    varchar(64)  NOT NULL COMMENT 'SHA-256 of the token the sign-in screen holds between the two steps',
    dch_DeviceHash   varchar(64)  NOT NULL,
    dch_Method       varchar(10)  NOT NULL COMMENT 'email (admin) | app (non-admin: the admins see the code in the CMS)',
    dch_CodeHash     varchar(64)  NOT NULL COMMENT 'HMAC of the 6-digit code',
    dch_CodePlain    varchar(6)   NULL COMMENT 'Only for method app, so admins can read it out; cleared when the challenge ends',
    dch_Attempts     tinyint      NOT NULL DEFAULT 0,
    dch_Outcome      varchar(12)  NULL COMMENT 'NULL = open | verified | superseded | failed | rejected',
    dch_UserAgent    varchar(255) NULL,
    dch_IpAddress    varchar(45)  NULL,
    dch_DateExpires  datetime     NOT NULL,
    dch_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dch_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (dch_ID),
    UNIQUE KEY idx_device_challenges_TokenHash (dch_TokenHash),
    KEY idx_device_challenges_StaffID_DateCreated (dch_StaffID, dch_DateCreated),
    KEY idx_device_challenges_Outcome_DateExpires (dch_Outcome, dch_DateExpires)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

ALTER TABLE sec_trusted_devices
    ADD CONSTRAINT fk_trusted_devices_StaffID FOREIGN KEY (tdv_StaffID) REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_device_challenges
    ADD CONSTRAINT fk_device_challenges_StaffID FOREIGN KEY (dch_StaffID) REFERENCES sec_staff_users (stf_ID);
