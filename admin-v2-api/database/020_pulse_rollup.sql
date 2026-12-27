-- Only the CLI summarizer writes here. The admin service reads it and still
-- checks current permissions and intersects every book with its live scope.
CREATE TABLE IF NOT EXISTS ay_v2_pulse_rollup (
  surface ENUM('all','pc','wap','app') NOT NULL,
  span_days TINYINT UNSIGNED NOT NULL,
  observed_at INT UNSIGNED NOT NULL,
  report JSON NOT NULL,
  PRIMARY KEY (surface,span_days)
) ENGINE=InnoDB;
