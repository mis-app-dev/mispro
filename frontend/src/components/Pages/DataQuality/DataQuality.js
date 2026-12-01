import React, { useState, useEffect, useMemo, useCallback } from "react";
import { useNavigate } from "react-router-dom";
import styles from "./DataQuality.module.css";
import {
  getDataQuality,
  ignoreDataQualityIssue,
  unignoreDataQualityIssue,
  getRegistrationOptions,
} from "../../../services/api";
import FixIssuePopup from "./FixIssuePopup";

const CATEGORIES = [
  { key: "identity", label: "Identity", hint: "NIK, NISN, KITAS" },
  { key: "academic", label: "Academic", hint: "Major, status, birth date" },
  { key: "personal", label: "Personal", hint: "Name, photo, country" },
  { key: "duplicates", label: "Duplicates", hint: "Registered twice" },
];

const LEVELS = ["ECP", "Elementary School", "Middle School", "High School"];
const GRADE_ORDER = ["N", "K1", "K2", "1", "2", "3", "4", "5", "6", "7", "8", "9", "10", "11", "12"];

const severityRank = (s) => (s === "error" ? 0 : 1);

const DataQuality = () => {
  const navigate = useNavigate();
  const [data, setData] = useState(null);
  const [schoolYears, setSchoolYears] = useState([]);
  const [schoolYearId, setSchoolYearId] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [majors, setMajors] = useState([]);

  const [tab, setTab] = useState("all");
  const [level, setLevel] = useState("");
  const [grade, setGrade] = useState("");
  const [severity, setSeverity] = useState("");
  const [search, setSearch] = useState("");
  const [view, setView] = useState("issue");

  const [fixTarget, setFixTarget] = useState(null);
  const [ignoreTarget, setIgnoreTarget] = useState(null);
  const [ignoreReason, setIgnoreReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [toast, setToast] = useState("");

  const load = useCallback(async (syId) => {
    setLoading(true);
    setError("");
    try {
      const res = await getDataQuality(syId);
      setData(res.data);
      setSchoolYears(res.school_years || []);
      setSchoolYearId(String(res.data.school_year_id));
    } catch (e) {
      setError(e.response?.data?.message || "Failed to check the data.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
    getRegistrationOptions()
      .then((opts) => setMajors(opts.majors || []))
      .catch(() => setMajors([]));
  }, [load]);

  useEffect(() => {
    if (!toast) return undefined;
    const t = setTimeout(() => setToast(""), 3500);
    return () => clearTimeout(t);
  }, [toast]);

  const studentsById = useMemo(() => {
    const map = {};
    (data?.students || []).forEach((s) => {
      map[s.id] = s;
    });
    return map;
  }, [data]);

  const source = useMemo(
    () => (tab === "ignored" ? data?.ignored || [] : data?.issues || []),
    [tab, data]
  );

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return source
      .filter((i) => tab === "all" || tab === "ignored" || i.category === tab)
      .filter((i) => {
        const s = studentsById[i.student_id];
        if (!s) return false;
        if (level && s.section !== level) return false;
        if (grade && String(s.grade) !== grade) return false;
        if (severity && i.severity !== severity) return false;
        if (q && !`${s.name} ${s.student_id}`.toLowerCase().includes(q)) return false;
        return true;
      })
      .sort((a, b) => {
        const d = severityRank(a.severity) - severityRank(b.severity);
        if (d !== 0) return d;
        const sa = studentsById[a.student_id];
        const sb = studentsById[b.student_id];
        const g = GRADE_ORDER.indexOf(String(sa.grade)) - GRADE_ORDER.indexOf(String(sb.grade));
        if (g !== 0) return g;
        return sa.name.localeCompare(sb.name);
      });
  }, [source, tab, level, grade, severity, search, studentsById]);

  const byStudent = useMemo(() => {
    const groups = {};
    filtered.forEach((i) => {
      (groups[i.student_id] = groups[i.student_id] || []).push(i);
    });
    return Object.entries(groups)
      .map(([id, issues]) => ({ student: studentsById[id], issues }))
      .sort(
        (a, b) =>
          b.issues.filter((i) => i.severity === "error").length -
            a.issues.filter((i) => i.severity === "error").length ||
          b.issues.length - a.issues.length ||
          a.student.name.localeCompare(b.student.name)
      );
  }, [filtered, studentsById]);

  const openIssuesOf = (studentId) =>
    (data?.issues || []).filter((i) => i.student_id === studentId);

  const handleFix = (issue) => {
    setFixTarget({
      student: studentsById[issue.student_id],
      issues: openIssuesOf(issue.student_id),
      focusRule: issue.rule,
    });
  };

  const handleIgnore = async () => {
    if (!ignoreTarget) return;
    setBusy(true);
    try {
      await ignoreDataQualityIssue({
        student_id: ignoreTarget.student_id,
        rule: ignoreTarget.rule,
        value: ignoreTarget.value,
        reason: ignoreReason.trim() || null,
      });
      setIgnoreTarget(null);
      setIgnoreReason("");
      setToast("Marked as correct. You can find it in the Ignored tab.");
      await load(schoolYearId);
    } catch (e) {
      setToast(e.response?.data?.message || "Failed to mark as correct.");
    } finally {
      setBusy(false);
    }
  };

  const handleUnignore = async (issue) => {
    setBusy(true);
    try {
      await unignoreDataQualityIssue(issue.ignore.id);
      setToast("The finding is shown again.");
      await load(schoolYearId);
    } catch (e) {
      setToast(e.response?.data?.message || "Failed to show the finding again.");
    } finally {
      setBusy(false);
    }
  };

  const handleFixed = async (message) => {
    setFixTarget(null);
    setToast(message);
    await load(schoolYearId);
  };

  const handleExport = async () => {
    const ExcelJS = (await import("exceljs")).default;
    const wb = new ExcelJS.Workbook();
    const ws = wb.addWorksheet("Data Quality");
    ws.columns = [
      { header: "Student ID", key: "student_id", width: 12 },
      { header: "Name", key: "name", width: 32 },
      { header: "Level", key: "section", width: 18 },
      { header: "Grade", key: "grade", width: 8 },
      { header: "Category", key: "category", width: 12 },
      { header: "Severity", key: "severity", width: 10 },
      { header: "Issue", key: "title", width: 36 },
      { header: "Value", key: "value", width: 36 },
      { header: "How to fix", key: "message", width: 80 },
    ];
    filtered.forEach((i) => {
      const s = studentsById[i.student_id];
      ws.addRow({
        student_id: s.student_id,
        name: s.name,
        section: s.section,
        grade: s.grade,
        category: CATEGORIES.find((c) => c.key === i.category)?.label || i.category,
        severity: i.severity === "error" ? "Error" : "Warning",
        title: i.title,
        value: i.value,
        message: i.message,
      });
    });
    ws.getRow(1).font = { bold: true, color: { argb: "FFFFFFFF" } };
    ws.getRow(1).fill = { type: "pattern", pattern: "solid", fgColor: { argb: "FF5F84FE" } };
    ws.views = [{ state: "frozen", ySplit: 1 }];
    ws.autoFilter = { from: "A1", to: "I1" };
    ws.getColumn("message").alignment = { wrapText: true, vertical: "top" };
    ws.getColumn("value").numFmt = "@";

    const buffer = await wb.xlsx.writeBuffer();
    const blob = new Blob([buffer], {
      type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    const tabLabel = tab === "all" ? "All" : tab === "ignored" ? "Ignored" : CATEGORIES.find((c) => c.key === tab)?.label;
    a.href = url;
    a.download = `Data Quality ${data.school_year.replace("/", "-")} ${tabLabel}.xlsx`;
    a.click();
    URL.revokeObjectURL(url);
  };

  const gradesForLevel = useMemo(() => {
    const set = new Set(
      (data?.students || [])
        .filter((s) => !level || s.section === level)
        .map((s) => String(s.grade))
    );
    return GRADE_ORDER.filter((g) => set.has(g));
  }, [data, level]);

  const renderIssueText = (issue) => (
    <div className={styles.issueText}>
      <div className={styles.issueTitle}>
        <span className={issue.severity === "error" ? styles.badgeError : styles.badgeWarning}>
          {issue.severity === "error" ? "Error" : "Warning"}
        </span>
        {issue.title}
      </div>
      <div className={styles.issueMessage}>{issue.message}</div>
      {issue.ignore && (
        <div className={styles.ignoreInfo}>
          Marked as correct by {issue.ignore.by || "unknown"}
          {issue.ignore.reason ? `: "${issue.ignore.reason}"` : ""}
        </div>
      )}
    </div>
  );

  const renderActions = (issue) =>
    tab === "ignored" ? (
      <button className={styles.btnSecondary} disabled={busy} onClick={() => handleUnignore(issue)}>
        Show again
      </button>
    ) : (
      <>
        <button className={styles.btnPrimary} onClick={() => handleFix(issue)}>
          Fix
        </button>
        <button
          className={styles.btnSecondary}
          onClick={() => {
            setIgnoreTarget(issue);
            setIgnoreReason("");
          }}
        >
          Ignore
        </button>
      </>
    );

  if (loading && !data) {
    return (
      <div className={styles.page}>
        <div className={styles.loading}>Checking student data...</div>
      </div>
    );
  }

  if (error && !data) {
    return (
      <div className={styles.page}>
        <div className={styles.errorBox}>{error}</div>
      </div>
    );
  }

  return (
    <div className={styles.page}>
      <div className={styles.header}>
        <div>
          <h1 className={styles.title}>Data Quality</h1>
          <p className={styles.subtitle}>
            {data.students_with_issues} of {data.total_students} active students in {data.school_year} have data
            to check. A finding disappears as soon as the data is correct.
          </p>
        </div>
        <label className={styles.syPicker}>
          School Year
          <select
            value={schoolYearId}
            onChange={(e) => {
              setSchoolYearId(e.target.value);
              load(e.target.value);
            }}
          >
            {schoolYears.map((sy) => (
              <option key={sy.school_year_id} value={sy.school_year_id}>
                {sy.year}
              </option>
            ))}
          </select>
        </label>
      </div>

      <div className={styles.cards}>
        {CATEGORIES.map((c) => {
          const s = data.summary[c.key];
          const total = s.error + s.warning;
          return (
            <button
              key={c.key}
              className={`${styles.card} ${tab === c.key ? styles.cardActive : ""}`}
              onClick={() => setTab(c.key)}
            >
              <div className={styles.cardTop}>
                <span className={styles.cardLabel}>{c.label}</span>
                <span className={styles.cardHint}>{c.hint}</span>
              </div>
              <div className={styles.cardTotal}>{total}</div>
              <div className={styles.cardSplit}>
                <span className={styles.textError}>{s.error} errors</span>
                <span className={styles.textWarning}>{s.warning} warnings</span>
              </div>
              <div className={styles.cardStudents}>{s.students} students</div>
            </button>
          );
        })}
      </div>

      <div className={styles.tabs}>
        {[{ key: "all", label: "All" }, ...CATEGORIES, { key: "ignored", label: `Ignored (${data.ignored.length})` }].map(
          (t) => (
            <button
              key={t.key}
              className={`${styles.tab} ${tab === t.key ? styles.tabActive : ""}`}
              onClick={() => setTab(t.key)}
            >
              {t.label}
            </button>
          )
        )}
      </div>

      <div className={styles.toolbar}>
        <select value={level} onChange={(e) => { setLevel(e.target.value); setGrade(""); }}>
          <option value="">All levels</option>
          {LEVELS.map((l) => (
            <option key={l} value={l}>{l}</option>
          ))}
        </select>
        <select value={grade} onChange={(e) => setGrade(e.target.value)}>
          <option value="">All grades</option>
          {gradesForLevel.map((g) => (
            <option key={g} value={g}>Grade {g}</option>
          ))}
        </select>
        <select value={severity} onChange={(e) => setSeverity(e.target.value)}>
          <option value="">Errors and warnings</option>
          <option value="error">Errors only</option>
          <option value="warning">Warnings only</option>
        </select>
        <input
          className={styles.search}
          placeholder="Search name or student ID..."
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <div className={styles.viewToggle}>
          <button className={view === "issue" ? styles.toggleActive : ""} onClick={() => setView("issue")}>
            Per issue
          </button>
          <button className={view === "student" ? styles.toggleActive : ""} onClick={() => setView("student")}>
            Per student
          </button>
        </div>
        <button className={styles.btnExport} onClick={handleExport} disabled={filtered.length === 0}>
          Export Excel
        </button>
      </div>

      <div className={styles.count}>
        {filtered.length} findings
        {view === "student" ? ` for ${byStudent.length} students` : ""}
        {loading ? " · refreshing..." : ""}
      </div>

      {filtered.length === 0 ? (
        <div className={styles.empty}>
          {tab === "ignored" ? "Nothing is marked as correct." : "No findings for this selection. 🎉"}
        </div>
      ) : view === "issue" ? (
        <div className={styles.tableWrap}>
          <table className={styles.table}>
            <thead>
              <tr>
                <th>Student</th>
                <th>Grade</th>
                <th>Issue</th>
                <th>Value</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {filtered.map((issue) => {
                const s = studentsById[issue.student_id];
                return (
                  <tr key={issue.key}>
                    <td className={styles.studentCell}>
                      <button className={styles.link} onClick={() => navigate(`/students/${s.id}`, { state: { fromList: true } })}>
                        {s.name}
                      </button>
                      <div className={styles.muted}>{s.student_id}</div>
                    </td>
                    <td className={styles.gradeCell}>
                      {s.grade}
                      <div className={styles.muted}>{s.section}</div>
                    </td>
                    <td>{renderIssueText(issue)}</td>
                    <td className={styles.valueCell}>{issue.value || <span className={styles.muted}>(empty)</span>}</td>
                    <td className={styles.actionsCell}>{renderActions(issue)}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      ) : (
        <div className={styles.studentList}>
          {byStudent.map(({ student, issues }) => (
            <div key={student.id} className={styles.studentCard}>
              <div className={styles.studentHead}>
                <div>
                  <button className={styles.link} onClick={() => navigate(`/students/${student.id}`, { state: { fromList: true } })}>
                    {student.name}
                  </button>
                  <span className={styles.muted}>
                    {" "}· {student.student_id} · Grade {student.grade} · {student.section}
                  </span>
                </div>
                {tab !== "ignored" && (
                  <button className={styles.btnPrimary} onClick={() => handleFix(issues[0])}>
                    Fix all ({issues.length})
                  </button>
                )}
              </div>
              <ul className={styles.chipList}>
                {issues.map((i) => (
                  <li key={i.key} className={i.severity === "error" ? styles.chipError : styles.chipWarning}>
                    <strong>{i.title}</strong>
                    {i.value ? <span className={styles.chipValue}> {i.value}</span> : null}
                    {tab === "ignored" && (
                      <button className={styles.chipButton} disabled={busy} onClick={() => handleUnignore(i)}>
                        Show again
                      </button>
                    )}
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      )}

      {fixTarget && (
        <FixIssuePopup
          student={fixTarget.student}
          issues={fixTarget.issues}
          focusRule={fixTarget.focusRule}
          majors={majors}
          onClose={() => setFixTarget(null)}
          onFixed={handleFixed}
        />
      )}

      {ignoreTarget && (
        <div className={styles.overlay} onClick={() => !busy && setIgnoreTarget(null)}>
          <div className={styles.modal} onClick={(e) => e.stopPropagation()}>
            <h3 className={styles.modalTitle}>Mark as correct</h3>
            <p className={styles.modalText}>
              <strong>{studentsById[ignoreTarget.student_id]?.name}</strong>: {ignoreTarget.title}
              {ignoreTarget.value ? ` (${ignoreTarget.value})` : ""}
            </p>
            <p className={styles.modalHint}>
              The finding is hidden while this value stays the same. If the data changes, it is checked again.
            </p>
            <textarea
              className={styles.textarea}
              placeholder="Reason (optional), for example: twins, checked against the family card"
              value={ignoreReason}
              maxLength={255}
              onChange={(e) => setIgnoreReason(e.target.value)}
            />
            <div className={styles.modalActions}>
              <button className={styles.btnSecondary} disabled={busy} onClick={() => setIgnoreTarget(null)}>
                Cancel
              </button>
              <button className={styles.btnPrimary} disabled={busy} onClick={handleIgnore}>
                {busy ? "Saving..." : "Mark as correct"}
              </button>
            </div>
          </div>
        </div>
      )}

      {toast && <div className={styles.toast}>{toast}</div>}
    </div>
  );
};

export default DataQuality;
