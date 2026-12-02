-- Clear only the placeholder previously generated for tenants created by invite code.
UPDATE `la_tenant` t
JOIN `la_tenant_invite_code` i ON i.used_tenant_id = t.id
LEFT JOIN `la_tenant_domain_alias` a ON a.tenant_id = t.id AND a.domain = t.domain_alias
SET t.domain_alias = '',
    t.domain_alias_enable = 1,
    t.update_time = UNIX_TIMESTAMP(),
    a.status = 0,
    a.delete_time = COALESCE(a.delete_time, UNIX_TIMESTAMP()),
    a.update_time = UNIX_TIMESTAMP()
WHERE t.access_mode = 'id'
  AND t.domain_alias REGEXP '^invite-[0-9a-f]{24}[.]invalid$';
