-- Every live listing must show at least one photo. Published listings without any photo are moved back to
-- draft; their owners see "add a photo to publish" on My listings and can publish again once a photo is added.
-- Safe to re-run.

UPDATE listings l
SET l.published = 0
WHERE l.published = 1
  AND NOT EXISTS (SELECT 1 FROM listing_images i WHERE i.listing_id = l.id);

INSERT IGNORE INTO schema_migrations (version) VALUES ('2026_12_06_require_listing_photos');
