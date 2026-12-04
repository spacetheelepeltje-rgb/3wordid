-- Bumperchat: switch on plate accounts that were created switched off.
-- Run ONCE on the server (phpMyAdmin, MySQL Workbench, or mysql). Optional: from now on the
-- code switches new plates and Bumperchat sign-ins on itself, so this only repairs old rows.
--
-- 1) 3wordid.enabled = 0 shows "This 3WordID is not active at the moment" to people who look
--    the plate up, and a plate-only account has no page in Bumperchat to switch it back on.
--    Only Bumperchat plates that were never edited after they were claimed are touched
--    (update_date within 2 s of creation_date), so a plate switched off on purpose stays off.
--    Check first:  SELECT id, threeword, enabled, creation_date, update_date FROM 3wordid
--                  WHERE claim_source = 'bumperchat' AND enabled = 0;
UPDATE 3wordid
   SET enabled = 1
 WHERE claim_source = 'bumperchat'
   AND (enabled IS NULL OR enabled <> 1)
   AND (update_date IS NULL OR ABS(TIMESTAMPDIFF(SECOND, creation_date, update_date)) <= 2);

-- 2) google_users.privacy_consent = 0 sends the owner to the privacy consent page before the
--    chat. Owners of a Bumperchat plate registered through the plate flow, which now counts
--    as accepting the service, so switch them on.
--    Check first:  SELECT DISTINCT u.id FROM google_users u JOIN 3wordid w ON w.user_id = u.id
--                  WHERE w.claim_source = 'bumperchat' AND (u.privacy_consent IS NULL OR u.privacy_consent <> 1);
UPDATE google_users u
  JOIN 3wordid w ON w.user_id = u.id
   SET u.privacy_consent = 1
 WHERE w.claim_source = 'bumperchat'
   AND (u.privacy_consent IS NULL OR u.privacy_consent <> 1);
