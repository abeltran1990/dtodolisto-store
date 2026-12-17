
# MySQL AI Schema Generation Standard
Version 2.0

This document is designed specifically for **AI tools (ChatGPT, Claude, Copilot, etc.)**
to ensure generated MySQL schemas always follow the internal database standards.

Use this specification whenever requesting SQL schema generation.

---

# 1. SQL Version

All SQL must be compatible with:

MySQL 8+

---

# 2. Table Naming Rules

Tables must follow:

snake_case  
plural names  
category prefix

Structure:

category_plural

The prefix identifies a **broad usage category**, not the specific
table or feature. A project should have only a small number of distinct
prefixes overall — generally **two or three** — grouping many tables
under each one. Do not mint a new prefix for every table.

Default categories (use these unless the project genuinely needs more):

| Prefix | Category | Covers |
|---|---|---|
| `web_` | Regular user navigation/interaction | Application domain objects the user directly navigates, views, or submits — pages, forms, content, locations, orders, contacts, etc. |
| `sta_` | Statistics | Data gathered to measure usage — pageviews, event logs, aggregated counts, analytics/reporting tables. |
| `sec_` | Security | Users, authentication tokens, API keys, sessions, permissions, anything access-control related. |

Examples:

web_locations  
web_pledges  
web_orders  
web_contacts  
sta_pageviews  
sta_events  
sec_users  
sec_api_keys  
sec_refresh_tokens

Only introduce a category beyond `web_` / `sta_` / `sec_` when a group
of tables clearly doesn't belong in any of the three — and keep the
total count of categories in a project low (two or three is typical).

---

# 3. Column Naming Rules

Columns must follow:

tbl_ColumnName

Rules:

• table's prefix (the category prefix from Section 2, e.g. `web_`, `sta_`, `sec_`)  
• underscore separator  
• PascalCase naming  

Examples:

usr_ID  
usr_UUID  
usr_FirstName  
usr_LastName  
usr_Email  
usr_DateCreated  
usr_IsActive

Note: because the prefix is now a shared category (Section 2), the same
prefix appears on every column of every table in that category — e.g.
both `web_locations.web_ID` and `web_pledges.web_ID` share the `web_`
column prefix. This is expected; the table name (not the column prefix)
is what disambiguates which table a column belongs to.

---

# 3a. Foreign Key Column Naming

A column that references a parent table's primary key must place `ID`
directly against the parent's name — with **no underscore between the
parent name and `ID`**.

Structure:

tbl_ParentNameID

Examples:

web_LocationID     -- references the parent "Location" row
sec_UserID         -- references the parent "User" row
sta_LocationID     -- references the parent "Location" row from a stats table

Incorrect (do not do this):

web_Location_ID    -- wrong: underscore before ID separates it from the name
web_LocationId      -- wrong: must be ID, all caps, not Id

This applies regardless of what category prefix the child table itself
uses — the `ID` suffix always sits immediately next to the referenced
parent's name, with the child table's own prefix still leading the
whole column name as usual (Section 3).

---

# 4. Primary Keys

Primary key format:

tbl_ID

Rules:

• integer type  
• AUTO_INCREMENT  
• declared after column definitions  

Example:

PRIMARY KEY (usr_ID)

---

# 5. Index Naming Rules

Indexes must be defined **inside CREATE TABLE**.

Structure:

idx_table_column

Examples:

idx_users_email  
idx_orders_date_created

Example SQL:

KEY idx_users_email (usr_email)

---

# 6. Foreign Keys

Foreign keys **must NOT be defined inside CREATE TABLE**.

They must be generated using **separate ALTER TABLE statements**.

Naming structure:

fk_childtable_parenttable

The referenced column on the child table follows the Section 3a rule
(`ID` directly against the parent name, no underscore).

Example:

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_users
FOREIGN KEY (web_UserID)
REFERENCES sec_users (usr_ID);

---

# 7. Allowed Data Types

AI tools must **only use the following data types**.

Numeric:

int  
decimal

Text:

varchar  
text

Boolean:

tinyint(1)

Dates:

datetime (preferred)  
timestamp

---

# 8. Boolean Naming

Structure:

tbl_IsState

Examples:

usr_IsActive  
usr_IsDeleted  
ord_IsPaid

---

# 9. UUID Columns

Structure:

tbl_UUID

Type:

varchar(36)

Examples:

usr_UUID  
ord_UUID

---

# 10. Date Columns

Structure:

tbl_DatePurpose

Examples:

usr_DateCreated  
usr_DateUpdated  
ord_DateCompleted

Preferred type:

datetime

---

# 11. Nullability Rules

By default, all columns must be **NULL** unless they fall into one of the following exceptions:

Exceptions — must be NOT NULL:

• Primary key columns (`tbl_ID`)  
• Foreign key columns that represent a required relationship  
• Unique identifier columns (`tbl_UUID`, `tbl_Token`, etc.)  
• Auto-populated date columns (`tbl_DateCreated`, `tbl_DateUpdated` with `DEFAULT CURRENT_TIMESTAMP`)

All other columns — including classification fields with defaults, free-text fields, optional FKs, and device or integration fields — must be declared `NULL`.

Example:

```sql
usr_FirstName    varchar(100) NULL,
usr_IsActive     tinyint(1)   NULL DEFAULT 1,
usr_DateDeleted  datetime     NULL,
usr_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP
```

---

# 12. SQL Generation Order

AI tools **must generate CREATE TABLE statements in this order**:

1. Column definitions
2. PRIMARY KEY
3. Index definitions
4. Closing parenthesis
5. Engine settings

Foreign keys must be generated afterwards.

---

# 13. Table Template

AI tools must use this template when generating tables.

CREATE TABLE table_name (

    column definitions,

    PRIMARY KEY (tbl_ID),
    KEY idx_table_Column (column)

) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_0900_ai_ci;

---

# 14. Example Table

CREATE TABLE sec_users (

    usr_ID           int          NOT NULL AUTO_INCREMENT,
    usr_UUID         varchar(36)  NOT NULL,
    usr_FirstName    varchar(100) NULL,
    usr_LastName     varchar(100) NULL,
    usr_Email        varchar(255) NULL,
    usr_IsActive     tinyint(1)   NULL DEFAULT 1,
    usr_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usr_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (usr_ID),
    KEY idx_users_Email (usr_Email)

) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_0900_ai_ci;

# 14a. Example Table With a Foreign Key Column

CREATE TABLE web_orders (

    ord_ID           int          NOT NULL AUTO_INCREMENT,
    ord_UserID       int          NOT NULL,
    ord_Total        decimal(10,2) NULL,
    ord_IsPaid       tinyint(1)   NULL DEFAULT 0,
    ord_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (ord_ID),
    KEY idx_orders_UserID (ord_UserID)

) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_users
FOREIGN KEY (ord_UserID)
REFERENCES sec_users (usr_ID);

Note `ord_UserID` (Section 3a): the `ID` sits directly against `User`,
with no underscore before it, even though `ord_` (the table's own
column prefix, Section 3) does have its usual underscore separator.

---

# 15. AI Prompt Template

Use this prompt when requesting schema generation from AI tools.

---

Generate MySQL 8 table DDL using the following rules:

Tables
- snake_case
- plural
- category prefix (broad usage grouping — 2-3 categories per project,
  default to web_ for user navigation/interaction, sta_ for statistics,
  sec_ for security; do not invent a new prefix per table)

Columns
- tbl_ColumnName
- PascalCase after prefix
- foreign key columns: ID placed directly against the parent name, no
  underscore before ID (e.g. web_LocationID, not web_Location_ID)

Nullability
- all columns NULL by default
- NOT NULL only for: primary keys, required foreign keys, UUID/token identifiers, auto-populated date columns

Primary Keys
- tbl_ID
- int AUTO_INCREMENT

Indexes
- defined inside CREATE TABLE
- format idx_table_Column

Foreign Keys
- generate separately using ALTER TABLE

Allowed Data Types
- int
- decimal
- varchar
- text
- tinyint
- datetime
- timestamp

Engine Settings
- InnoDB
- utf8mb4
- utf8mb4_0900_ai_ci

Structure Order
1 columns
2 primary key
3 indexes

---

End of AI Schema Generation Standard
