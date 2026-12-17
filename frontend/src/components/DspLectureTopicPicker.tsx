"use client";

import {
  getLectureLeafPaths,
  getLectureScopedLeafKeys,
  getSubtreeLeafPaths,
  getTopicChildren,
  scopedTopicKey,
  type DspTopicNode,
  type SelectableLectureShape,
} from "@/lib/dspTopics";

export interface DspSelectableLectureItem extends SelectableLectureShape {
  week_no: number;
  planned_days?: number;
  planned_sessions: number;
  planned_minutes: number;
  actual_sessions_count?: number;
  actual_minutes_spent?: number;
  completion_pct: number;
}

function TopicBranch({
  lectureId,
  node,
  prefix,
  depth,
  coveredSet,
  disabled,
  onToggleKeys,
}: {
  lectureId: number;
  node: DspTopicNode;
  prefix: string;
  depth: number;
  coveredSet: Set<string>;
  disabled: boolean;
  onToggleKeys: (keys: string[], checked: boolean) => void;
}) {
  const label = (node.topic || "").trim();
  if (!label || depth > 8) return null;

  const fullPath = prefix ? `${prefix} → ${label}` : label;
  const children = getTopicChildren(node);
  const leafKeys = getSubtreeLeafPaths(node, prefix).map((p) => scopedTopicKey(lectureId, p));
  const checkedCount = leafKeys.filter((k) => coveredSet.has(k)).length;
  const allChecked = leafKeys.length > 0 && checkedCount === leafKeys.length;
  const someChecked = checkedCount > 0 && checkedCount < leafKeys.length;

  return (
    <div className={depth > 0 ? "pl-3 border-l border-slate-200/80 ml-1.5" : ""}>
      <label
        className={`flex items-start gap-1.5 py-0.5 text-[10px] leading-snug ${
          disabled ? "cursor-not-allowed opacity-70" : "cursor-pointer hover:text-[#3B4FBF]"
        }`}
      >
        <input
          type="checkbox"
          disabled={disabled}
          checked={allChecked}
          ref={(el) => {
            if (el) el.indeterminate = someChecked;
          }}
          onChange={(ev) => onToggleKeys(leafKeys, ev.target.checked)}
          className="mt-0.5 shrink-0 accent-[#3B4FBF]"
        />
        <span className="min-w-0">
          <span className={children.length > 0 ? "font-semibold text-[#010440]" : "text-slate-700"}>
            {label}
          </span>
          {children.length > 0 && (
            <span className="ml-1 font-mono text-[9px] text-slate-400">
              ({checkedCount}/{leafKeys.length})
            </span>
          )}
        </span>
      </label>
      {children.length > 0 && (
        <div className="space-y-0.5">
          {children.map((child, idx) => (
            <TopicBranch
              key={`${fullPath}-${idx}`}
              lectureId={lectureId}
              node={child}
              prefix={fullPath}
              depth={depth + 1}
              coveredSet={coveredSet}
              disabled={disabled}
              onToggleKeys={onToggleKeys}
            />
          ))}
        </div>
      )}
    </div>
  );
}

export function DspLectureTopicPicker({
  lectures,
  selectedLectureIds,
  coveredTopicKeys,
  disabled,
  maxHeightClass = "max-h-48",
  onToggleLecture,
  onToggleTopicKeys,
}: {
  lectures: DspSelectableLectureItem[];
  selectedLectureIds: number[];
  coveredTopicKeys: string[];
  disabled: boolean;
  maxHeightClass?: string;
  onToggleLecture: (lec: DspSelectableLectureItem, checked: boolean) => void;
  onToggleTopicKeys: (keys: string[], checked: boolean) => void;
}) {
  const coveredSet = new Set(coveredTopicKeys);

  return (
    <div className={`space-y-1.5 ${maxHeightClass} overflow-y-auto ocs-scroll`}>
      {lectures.map((lec) => {
        const checked = selectedLectureIds.includes(lec.id);
        const hasTree = Array.isArray(lec.topics) && lec.topics.length > 0;
        const fallbackLeaves = hasTree ? [] : getLectureLeafPaths(lec);
        const allLecKeys = getLectureScopedLeafKeys(lec);
        const checkedLecCount = allLecKeys.filter((k) => coveredSet.has(k)).length;

        return (
          <div
            key={lec.id}
            className={`rounded-[4px] border text-[10px] leading-snug ${
              checked ? "bg-white border-[#3B4FBF]" : "bg-white/65 border-slate-200"
            }`}
          >
            <label
              className={`flex items-start gap-1.5 p-1.5 ${
                disabled ? "cursor-not-allowed opacity-75" : "cursor-pointer"
              }`}
            >
              <input
                type="checkbox"
                disabled={disabled}
                checked={checked}
                onChange={(ev) => onToggleLecture(lec, ev.target.checked)}
                className="mt-0.5 shrink-0 accent-[#010440]"
              />
              <span className="min-w-0 flex-1">
                <span className="block">
                  <strong>L{lec.lecture_no}</strong> · {lec.lecture_name || lec.topic_name}
                </span>
                <span className="block text-[9px] text-slate-500 font-mono">
                  Wk {lec.week_no} · {lec.planned_sessions}s ({lec.planned_minutes}m) ·{" "}
                  {lec.completion_pct}% done
                  {checked && allLecKeys.length > 0
                    ? ` · ${checkedLecCount}/${allLecKeys.length} subtopics ticked`
                    : ""}
                </span>
              </span>
            </label>

            {checked && allLecKeys.length > 0 && (
              <div className="px-2 pb-1.5 pt-1 border-t border-slate-100 bg-[#F6F8FA]/80 space-y-1">
                <div className="flex items-center justify-between gap-2 text-[9px]">
                  <span className="font-bold uppercase tracking-wide text-[#4B71BF]">
                    Tick Topics / Subtopics Taught
                  </span>
                  {!disabled && (
                    <span className="inline-flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => onToggleTopicKeys(allLecKeys, true)}
                        className="font-bold text-[#3B4FBF] hover:underline"
                      >
                        All
                      </button>
                      <span className="text-slate-300">|</span>
                      <button
                        type="button"
                        onClick={() => onToggleTopicKeys(allLecKeys, false)}
                        className="font-semibold text-slate-500 hover:underline"
                      >
                        None
                      </button>
                    </span>
                  )}
                </div>

                {hasTree ? (
                  <div className="space-y-0.5">
                    {(lec.topics || []).map((node, idx) => (
                      <TopicBranch
                        key={`${lec.id}-root-${idx}`}
                        lectureId={lec.id}
                        node={node}
                        prefix=""
                        depth={0}
                        coveredSet={coveredSet}
                        disabled={disabled}
                        onToggleKeys={onToggleTopicKeys}
                      />
                    ))}
                  </div>
                ) : (
                  <div className="space-y-0.5">
                    {fallbackLeaves.map((leaf) => {
                      const key = scopedTopicKey(lec.id, leaf);
                      return (
                        <label
                          key={key}
                          className={`flex items-start gap-1.5 py-0.5 text-[10px] ${
                            disabled ? "cursor-not-allowed opacity-70" : "cursor-pointer"
                          }`}
                        >
                          <input
                            type="checkbox"
                            disabled={disabled}
                            checked={coveredSet.has(key)}
                            onChange={(ev) => onToggleTopicKeys([key], ev.target.checked)}
                            className="mt-0.5 shrink-0 accent-[#3B4FBF]"
                          />
                          <span className="text-slate-700">{leaf}</span>
                        </label>
                      );
                    })}
                  </div>
                )}
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
