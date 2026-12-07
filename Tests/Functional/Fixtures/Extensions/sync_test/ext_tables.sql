create table tt_content (
	tx_synctest_parent int(11) unsigned DEFAULT '0' NOT NULL,
	tx_synctest_children int(11) unsigned DEFAULT '0' NOT NULL
);

create table sys_file_reference (
	tx_synctest_focus text
);
