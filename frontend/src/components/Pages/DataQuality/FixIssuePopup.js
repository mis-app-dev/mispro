import React, { useState, useMemo, useEffect } from "react";
import { useNavigate } from "react-router-dom";
import styles from "./DataQuality.module.css";
import {
  updateStudent,
  changeEnrollmentToTransferee,
  fetchAuthenticatedImage,
} from "../../../services/api";
import placeholder from "../../../assets/user.svg";

// Field order in the popup and how each field is edited.
const FIELDS = {
  first_name: { label: "First Name", type: "text" },
  middle_name: { label: "Middle Name", type: "text", hint: "Leave empty if the student has none." },
  last_name: { label: "Last Name", type: "text", hint: "Leave empty if the student has none." },
  nik: { label: "NIK", type: "text", digits: 16, hint: "16 digits, from the family card (KK)." },
  nisn: { label: "NISN", type: "text", digits: 10, hint: "10 digits, from Dapodik or the previous school." },
  kitas: { label: "KITAS", type: "text" },
  date_of_birth: { label: "Date of Birth", type: "date" },
  gender: { label: "Gender", type: "select", options: [{ value: "MALE", label: "Male" }, { value: "FEMALE", label: "Female" }] },
  citizenship: {
    label: "Citizenship",
    type: "select",
    options: [{ value: "Indonesia", label: "Indonesia" }, { value: "Non Indonesia", label: "Non Indonesia" }],
  },
  country: { label: "Country", type: "text" },
  major_id: { label: "Major", type: "major" },
  photo: { label: "Photo", type: "photo" },
};

const ORDER = Object.keys(FIELDS);

/** Birth date hidden in a NIK (digits 7-12, DDMMYY; 40 is added to the day for girls). */
const nikInfo = (nik) => {
  const d = String(nik || "").replace(/\D/g, "");
  if (d.length !== 16) return null;
  let day = parseInt(d.slice(6, 8), 10);
  const female = day > 40;
  if (female) day -= 40;
  return {
    date: `${String(day).padStart(2, "0")}-${d.slice(8, 10)}-${d.slice(10, 12)}`,
    gender: female ? "FEMALE" : "MALE",
  };
};

/** YYYY-MM-DD as DD-MM-YY, the way a NIK stores it. */
const shortDate = (iso) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || "");
  return m ? `${m[3]}-${m[2]}-${m[1].slice(2)}` : "-";
};

const FixIssuePopup = ({ student, issues, focusRule, majors, onClose, onFixed }) => {
  const navigate = useNavigate();
  const fieldKeys = useMemo(() => {
    const set = new Set();
    issues.forEach((i) => (i.fields || []).forEach((f) => set.add(f)));
    return ORDER.filter((f) => set.has(f));
  }, [issues]);

  const initial = useMemo(() => {
    const v = {};
    fieldKeys.forEach((f) => {
      v[f] = f === "photo" ? null : student[f] === null || student[f] === undefined ? "" : String(student[f]);
    });
    return v;
  }, [fieldKeys, student]);

  const [values, setValues] = useState(initial);
  const [fieldErrors, setFieldErrors] = useState({});
  const [message, setMessage] = useState("");
  const [saving, setSaving] = useState(false);
  const [photoPreview, setPhotoPreview] = useState(placeholder);
  const [confirmTransferee, setConfirmTransferee] = useState(false);

  useEffect(() => {
    if (!fieldKeys.includes("photo") || !student.photo_url) return;
    fetchAuthenticatedImage(student.photo_url).then((url) => url && setPhotoPreview(url));
  }, [fieldKeys, student.photo_url]);

  const transfereeIssue = issues.find((i) => i.action === "transferee");
  const suggestions = issues.filter((i) => i.suggestion && Object.keys(i.suggestion).length > 0);

  const setValue = (field, value) => {
    setValues((prev) => ({ ...prev, [field]: value }));
    setFieldErrors((prev) => ({ ...prev, [field]: undefined }));
  };

  const applySuggestion = (issue) => {
    setValues((prev) => ({ ...prev, ...issue.suggestion }));
  };

  const changed = fieldKeys.filter((f) =>
    f === "photo" ? values.photo instanceof File : (values[f] ?? "") !== (initial[f] ?? "")
  );

  const validate = () => {
    const errs = {};
    fieldKeys.forEach((f) => {
      const def = FIELDS[f];
      const v = String(values[f] ?? "").trim();
      if (def.digits && v !== "" && !new RegExp(`^\\d{${def.digits}}$`).test(v)) {
        errs[f] = `${def.label} must be exactly ${def.digits} digits.`;
      }
      if (def.digits && v !== "" && /^(\d)\1+$/.test(v)) {
        errs[f] = `${def.label} cannot be one repeated digit.`;
      }
    });
    if (fieldKeys.includes("first_name") && String(values.first_name ?? "").trim() === "") {
      errs.first_name = "First name is required.";
    }
    if (fieldKeys.includes("nisn") && String(values.nisn ?? "").trim() === "") {
      errs.nisn = "NISN is required.";
    }
    setFieldErrors(errs);
    return Object.keys(errs).length === 0;
  };

  const handleSave = async () => {
    setMessage("");
    if (changed.length === 0) {
      setMessage("Nothing was changed.");
      return;
    }
    if (!validate()) return;

    const payload = {};
    changed.forEach((f) => {
      payload[f] = f === "photo" ? values.photo : String(values[f] ?? "").trim();
    });

    setSaving(true);
    try {
      await updateStudent(student.id, payload);
      onFixed(`Saved for ${student.name}. The list is checked again.`);
    } catch (e) {
      const errs = e.response?.data?.errors;
      if (errs) {
        const mapped = {};
        Object.entries(errs).forEach(([k, v]) => {
          mapped[k] = Array.isArray(v) ? v[0] : String(v);
        });
        setFieldErrors(mapped);
        setMessage("Some values were not accepted. Check the fields marked in red.");
      } else {
        setMessage(e.response?.data?.message || "Failed to save.");
      }
    } finally {
      setSaving(false);
    }
  };

  const handleTransferee = async () => {
    setSaving(true);
    setMessage("");
    try {
      await changeEnrollmentToTransferee(student.enrollment_id);
      onFixed(`${student.name} is now registered as Transferee.`);
    } catch (e) {
      setMessage(e.response?.data?.message || "Failed to change the status.");
      setSaving(false);
    }
  };

  const nikNow = nikInfo(values.nik ?? student.nik);
  const showNikHelper = issues.some((i) => i.rule === "nik_birth_date" || i.rule === "nik_gender");

  const renderField = (f) => {
    const def = FIELDS[f];
    const err = fieldErrors[f];
    let input;
    if (def.type === "select" || def.type === "major") {
      const options =
        def.type === "major"
          ? majors.map((m) => ({ value: String(m.major_id), label: m.name }))
          : def.options;
      input = (
        <select className={err ? styles.inputError : styles.input} value={values[f] ?? ""} onChange={(e) => setValue(f, e.target.value)}>
          <option value="" disabled>
            Select...
          </option>
          {options.map((o) => (
            <option key={o.value} value={o.value}>
              {o.label}
            </option>
          ))}
        </select>
      );
    } else if (def.type === "photo") {
      input = (
        <div className={styles.photoRow}>
          <img
            src={values.photo instanceof File ? URL.createObjectURL(values.photo) : photoPreview}
            alt={student.name}
            className={styles.photoPreview}
          />
          <input type="file" accept="image/png,image/jpeg" onChange={(e) => setValue("photo", e.target.files?.[0] || null)} />
        </div>
      );
    } else {
      input = (
        <input
          className={err ? styles.inputError : styles.input}
          type={def.type}
          inputMode={def.digits ? "numeric" : undefined}
          maxLength={def.digits || 100}
          value={values[f] ?? ""}
          onChange={(e) => setValue(f, def.digits ? e.target.value.replace(/\D/g, "") : e.target.value)}
        />
      );
    }

    return (
      <div key={f} className={styles.field}>
        <label className={styles.fieldLabel}>
          {def.label}
          {changed.includes(f) && <span className={styles.changedMark}>changed</span>}
        </label>
        {input}
        {err ? <div className={styles.fieldError}>{err}</div> : def.hint ? <div className={styles.fieldHint}>{def.hint}</div> : null}
      </div>
    );
  };

  return (
    <div className={styles.overlay} onClick={() => !saving && onClose()}>
      <div className={`${styles.modal} ${styles.modalWide}`} onClick={(e) => e.stopPropagation()}>
        <h3 className={styles.modalTitle}>
          Fix: {student.name}
          <span className={styles.muted}>
            {" "}
            · {student.student_id} · Grade {student.grade} · {student.section}
          </span>
        </h3>

        <ul className={styles.fixIssueList}>
          {issues.map((i) => (
            <li key={i.key} className={`${i.severity === "error" ? styles.chipError : styles.chipWarning} ${i.rule === focusRule ? styles.chipFocus : ""}`}>
              <strong>{i.title}</strong>
              {i.value ? <span className={styles.chipValue}> {i.value}</span> : null}
              <div className={styles.chipMessage}>{i.message}</div>
              {i.related && (
                <div className={styles.related}>
                  Other record:{" "}
                  {i.related.map((r) => (
                    <button
                      key={r.id}
                      className={styles.link}
                      onClick={() => navigate(`/students/${r.id}`, { state: { fromList: true } })}
                    >
                      {r.name} ({r.student_id})
                    </button>
                  ))}
                </div>
              )}
            </li>
          ))}
        </ul>

        {suggestions.map((i) => (
          <div key={`s-${i.key}`} className={styles.suggestion}>
            Suggestion for "{i.title}":{" "}
            <strong>
              {["first_name", "middle_name", "last_name"]
                .map((f) => (f in i.suggestion ? i.suggestion[f] : values[f]))
                .filter((p) => p)
                .join(" ")}
            </strong>
            <button className={styles.btnSecondary} onClick={() => applySuggestion(i)}>
              Use this
            </button>
          </div>
        ))}

        {showNikHelper && nikNow && (
          <div className={styles.nikHelper}>
            From the NIK: born <strong>{nikNow.date}</strong>, <strong>{nikNow.gender.toLowerCase()}</strong>. In the data: born{" "}
            <strong>{shortDate(values.date_of_birth || student.date_of_birth)}</strong>
            , <strong>{String(values.gender || student.gender || "-").toLowerCase()}</strong>.
          </div>
        )}

        {fieldKeys.length > 0 && <div className={styles.fieldGrid}>{fieldKeys.map(renderField)}</div>}

        {transfereeIssue && (
          <div className={styles.transfereeBox}>
            <div>
              Registered as <strong>New</strong> in grade {student.grade}. A student new to the school who joins this grade is a
              transferee.
            </div>
            {confirmTransferee ? (
              <div className={styles.inlineConfirm}>
                Change this registration to Transferee?
                <button className={styles.btnSecondary} disabled={saving} onClick={() => setConfirmTransferee(false)}>
                  No
                </button>
                <button className={styles.btnPrimary} disabled={saving} onClick={handleTransferee}>
                  Yes, change
                </button>
              </div>
            ) : (
              <button className={styles.btnPrimary} disabled={saving} onClick={() => setConfirmTransferee(true)}>
                Change to Transferee
              </button>
            )}
          </div>
        )}

        {message && <div className={styles.formMessage}>{message}</div>}

        <div className={styles.modalActions}>
          <button
            className={styles.btnLink}
            onClick={() => navigate(`/students/${student.id}`, { state: { fromList: true } })}
          >
            Open full profile
          </button>
          <div className={styles.spacer} />
          <button className={styles.btnSecondary} disabled={saving} onClick={onClose}>
            Cancel
          </button>
          {fieldKeys.length > 0 && (
            <button className={styles.btnPrimary} disabled={saving || changed.length === 0} onClick={handleSave}>
              {saving ? "Saving..." : `Save${changed.length ? ` (${changed.length})` : ""}`}
            </button>
          )}
        </div>
      </div>
    </div>
  );
};

export default FixIssuePopup;
