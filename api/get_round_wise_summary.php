<?php
header("Content-Type: application/json");
require "../includes/connection.php";

function sendRoundWiseSummary(array $payload): void
{
    echo json_encode($payload);
    exit;
}

function roundWiseApiSectionPercentage(
    array $coach_rows,
    int $target_units,
    int $target_per_coach,
    int $total_questions,
    int $highest_marking
): array {
    $percentage_sum = 0.0;

    foreach ($coach_rows as $row) {
        $feedback_sum = (float) ($row["feedback_sum"] ?? 0);
        $passenger_count = (int) ($row["total_passenger_count"] ?? 0);
        $effective_target = ($passenger_count <= $target_per_coach && $target_per_coach > 0)
            ? $target_per_coach
            : $passenger_count;
        $denominator = $total_questions * $highest_marking * $effective_target;

        if ($denominator > 0) {
            $percentage_sum += ($feedback_sum / $denominator) * 100;
        }
    }

    $target_units = max(0, $target_units);
    $divisor = max($target_units, count($coach_rows));

    return [
        "avg_percentage" => number_format(
            $divisor > 0 ? round($percentage_sum / $divisor, 2) : 0,
            2,
            ".",
            ""
        ),
        "percentage_sum" => $percentage_sum,
        "divisor" => $divisor,
        "target_units" => $target_units,
        "achieved_units" => count($coach_rows)
    ];
}

$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    sendRoundWiseSummary([
        "train_data" => [],
        "message" => "Invalid request payload"
    ]);
}

$grade = trim((string) ($data["grade"] ?? ""));
// Mobile clients may send labels such as "D - Thursday"; the database stores only "D".
$grade = trim(explode("-", $grade, 2)[0]);
$train_up = $data["train_up"] ?? [];
$date_from = trim((string) ($data["from"] ?? ""));
$date_to = trim((string) ($data["to"] ?? ""));
$station_id = trim((string) ($data["station_id"] ?? ""));

$response = [
    "train_data" => []
];

if ($grade === "" || $date_from === "" || $date_to === "" || $station_id === "") {
    $response["message"] = "Missing required parameters";
    sendRoundWiseSummary($response);
}

if (!is_array($train_up)) {
    $train_up = [$train_up];
}

$train_up = array_values(array_filter(array_map(
    static function ($train_no) {
        return trim((string) $train_no);
    },
    $train_up
), static function ($train_no) {
    return $train_no !== "";
}));

if ($train_up === []) {
    sendRoundWiseSummary($response);
}

$placeholders = implode(",", array_fill(0, count($train_up), "?"));

$sqlTrain = "
SELECT
    train_no,
    COALESCE(no_ac_coach, 0) AS no_ac_coach,
    COALESCE(feed_per_ac_coach, 0) AS feed_per_ac_coach,
    COALESCE(no_non_ac_coach, 0) AS no_non_ac_coach,
    COALESCE(feed_per_non_ac_coach, 0) AS feed_per_non_ac_coach,
    COALESCE(feedback_tte, 0) AS feedback_tte,
    (
        COALESCE(no_ac_coach, 0) * COALESCE(feed_per_ac_coach, 0) +
        COALESCE(no_non_ac_coach, 0) * COALESCE(feed_per_non_ac_coach, 0)
    ) AS total_feed
FROM base_fb_target
WHERE train_no IN ($placeholders)
  AND station = ?";

$params = $train_up;
$params[] = $station_id;
// Match the web report, which treats train and station IDs as integers.
$type_str = str_repeat("i", count($params));

$stmt = $mysqli->prepare($sqlTrain);
if (!$stmt) {
    $response["message"] = "Failed to prepare target query";
    sendRoundWiseSummary($response);
}

$stmt->bind_param($type_str, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$from = $date_from . " 00:00:00";
$to = $date_to . " 23:59:59";
$train_ids = array_map("intval", $train_up);
$psi_placeholders = implode(",", array_fill(0, count($train_ids), "?"));
$psi_sql = "
SELECT
    p.train_no,
    p.coach_type,
    p.coach_no,
    SUM(f.value) AS feedback_sum,
    COUNT(DISTINCT p.id) AS total_passenger_count
FROM OBHS_feedback f
JOIN OBHS_passenger p ON p.id = f.passenger_id
WHERE p.train_no IN ($psi_placeholders)
  AND p.grade = ?
  AND p.station_id = ?
  AND p.created BETWEEN ? AND ?
GROUP BY p.train_no, p.coach_type, p.coach_no";

$psi_stmt = $mysqli->prepare($psi_sql);
if (!$psi_stmt) {
    $stmt->close();
    $response["message"] = "Failed to prepare PSI feedback query";
    sendRoundWiseSummary($response);
}

$psi_params = $train_ids;
$psi_params[] = $grade;
$psi_params[] = (int) $station_id;
$psi_params[] = $from;
$psi_params[] = $to;
$psi_types = str_repeat("i", count($train_ids)) . "siss";
$psi_stmt->bind_param($psi_types, ...$psi_params);
$psi_stmt->execute();
$psi_result = $psi_stmt->get_result();

$coach_feedback = [];
while ($row = $psi_result->fetch_assoc()) {
    $coach_feedback[(string) (int) $row["train_no"]][$row["coach_type"]][] = $row;
}

$sqlPsiConfig = "
SELECT
    (SELECT COALESCE(MAX(value), 0) FROM OBHS_marking WHERE station_id = ?) AS highest_marking,
    (SELECT COUNT(*) FROM OBHS_questions WHERE station_id = ? AND type = 'AC') AS ac_questions,
    (SELECT COUNT(*) FROM OBHS_questions WHERE station_id = ? AND type = 'NON-AC') AS non_ac_questions";
$psi_config_stmt = $mysqli->prepare($sqlPsiConfig);
if (!$psi_config_stmt) {
    $psi_stmt->close();
    $stmt->close();
    $response["message"] = "Failed to prepare PSI configuration query";
    sendRoundWiseSummary($response);
}

$station_no_id = (int) $station_id;
$psi_config_stmt->bind_param("iii", $station_no_id, $station_no_id, $station_no_id);
$psi_config_stmt->execute();
$psi_config = $psi_config_stmt->get_result()->fetch_assoc() ?? [];
$highest_marking = (int) ($psi_config["highest_marking"] ?? 0);
$question_counts = [
    "AC" => (int) ($psi_config["ac_questions"] ?? 0),
    "NON-AC" => (int) ($psi_config["non_ac_questions"] ?? 0)
];

$report_totals = [
    "target" => [
        "ac_coaches" => 0,
        "non_ac_coaches" => 0,
        "ac_feedback" => 0,
        "non_ac_feedback" => 0,
        "tte_feedback" => 0,
        "total_feedback" => 0
    ],
    "achieved" => [
        "ac_coaches" => 0,
        "non_ac_coaches" => 0,
        "ac_feedback" => 0,
        "non_ac_feedback" => 0,
        "tte_feedback" => 0,
        "total_feedback" => 0
    ]
];
$combined_psi_sections = [
    "ac" => ["percentage_sum" => 0.0, "divisor" => 0, "target_units" => 0],
    "non_ac" => ["percentage_sum" => 0.0, "divisor" => 0, "target_units" => 0],
    "tte" => ["percentage_sum" => 0.0, "divisor" => 0, "target_units" => 0]
];

$sqlAch = "
SELECT
    COUNT(DISTINCT CASE WHEN coach_type != 'TTE' THEN coach_no END) AS distinct_coaches,
    COUNT(DISTINCT CASE WHEN coach_type = 'AC' THEN coach_no END) AS ac_achived_coaches,
    COUNT(DISTINCT CASE WHEN coach_type = 'NON-AC' THEN coach_no END) AS non_ac_achived_coaches,
    COUNT(CASE WHEN coach_type = 'AC' THEN 1 END) AS ac_count,
    COUNT(CASE WHEN coach_type = 'NON-AC' THEN 1 END) AS non_ac_count,
    COUNT(CASE WHEN coach_type = 'TTE' THEN 1 END) AS tte_count
FROM OBHS_passenger
WHERE train_no = ?
  AND grade = ?
  AND station_id = ?
  AND created BETWEEN ? AND ?";

$stmt2 = $mysqli->prepare($sqlAch);
if (!$stmt2) {
    $psi_config_stmt->close();
    $psi_stmt->close();
    $stmt->close();
    $response["message"] = "Failed to prepare achieved query";
    sendRoundWiseSummary($response);
}

while ($t = $res->fetch_assoc()) {
    $train_no = (string) ($t["train_no"] ?? "");
    $train_no_id = (int) $train_no;

    $target_ac = (int) ($t["no_ac_coach"] ?? 0);
    $target_feed_ac = (int) ($t["feed_per_ac_coach"] ?? 0);
    $target_non_ac = (int) ($t["no_non_ac_coach"] ?? 0);
    $target_feed_non_ac = (int) ($t["feed_per_non_ac_coach"] ?? 0);
    $target_tte = (int) ($t["feedback_tte"] ?? 0);
    $target_total_feed = (int) ($t["total_feed"] ?? 0);

    // This binding and query match acheived_feedback() in round_wise_summary.php.
    $stmt2->bind_param("isiss", $train_no_id, $grade, $station_no_id, $from, $to);
    $stmt2->execute();
    $ach = $stmt2->get_result()->fetch_assoc() ?? [];

    $achieved_distinct_coaches = (int) ($ach["distinct_coaches"] ?? 0);
    $achieved_ac_coaches = (int) ($ach["ac_achived_coaches"] ?? 0);
    $achieved_non_ac_coaches = (int) ($ach["non_ac_achived_coaches"] ?? 0);
    $achieved_ac = (int) ($ach["ac_count"] ?? 0);
    $achieved_non_ac = (int) ($ach["non_ac_count"] ?? 0);
    $achieved_tte = (int) ($ach["tte_count"] ?? 0);

    $total_achieved = $achieved_ac + $achieved_non_ac + $achieved_tte;
    $target_coach_feedback_ac = $target_ac * $target_feed_ac;
    $target_coach_feedback_non_ac = $target_non_ac * $target_feed_non_ac;
    $train_coach_feedback = $coach_feedback[(string) $train_no_id] ?? [];
    $sections = [
        "ac" => roundWiseApiSectionPercentage(
            $train_coach_feedback["AC"] ?? [],
            $target_ac,
            $target_feed_ac,
            $question_counts["AC"],
            $highest_marking
        ),
        "non_ac" => roundWiseApiSectionPercentage(
            $train_coach_feedback["NON-AC"] ?? [],
            $target_non_ac,
            $target_feed_non_ac,
            $question_counts["NON-AC"],
            $highest_marking
        ),
        "tte" => roundWiseApiSectionPercentage(
            $train_coach_feedback["TTE"] ?? [],
            $target_tte,
            $target_tte,
            $question_counts["AC"],
            $highest_marking
        )
    ];

    $active_psi_sections = [];
    foreach ($sections as $section_name => $section) {
        $combined_psi_sections[$section_name]["percentage_sum"] += $section["percentage_sum"];
        $combined_psi_sections[$section_name]["divisor"] += $section["divisor"];
        $combined_psi_sections[$section_name]["target_units"] += $section["target_units"];

        if ($section["target_units"] > 0) {
            $active_psi_sections[] = [
                "total" => $section["target_units"],
                "percent" => $section["avg_percentage"]
            ];
        }
    }
    $avg_psi = 0.0;
    if ($active_psi_sections !== []) {
        $avg_psi = round(
            array_sum(array_map(
                static function ($section) {
                    return (float) $section["percent"];
                },
                $active_psi_sections
            )) / count($active_psi_sections),
            2
        );
    }

    $report_totals["target"]["ac_coaches"] += $target_ac;
    $report_totals["target"]["non_ac_coaches"] += $target_non_ac;
    $report_totals["target"]["ac_feedback"] += $target_coach_feedback_ac;
    $report_totals["target"]["non_ac_feedback"] += $target_coach_feedback_non_ac;
    $report_totals["target"]["tte_feedback"] += $target_tte;
    $report_totals["target"]["total_feedback"] += $target_coach_feedback_ac + $target_coach_feedback_non_ac + $target_tte;
    $report_totals["achieved"]["ac_coaches"] += $achieved_ac_coaches;
    $report_totals["achieved"]["non_ac_coaches"] += $achieved_non_ac_coaches;
    $report_totals["achieved"]["ac_feedback"] += $achieved_ac;
    $report_totals["achieved"]["non_ac_feedback"] += $achieved_non_ac;
    $report_totals["achieved"]["tte_feedback"] += $achieved_tte;
    $report_totals["achieved"]["total_feedback"] += $total_achieved;

    $response["train_data"][] = [
        "train_no" => $train_no,
        "target" => [
            "ac" => $target_ac,
            "non_ac" => $target_non_ac,
            "feed_ac" => $target_feed_ac,
            "feed_non_ac" => $target_feed_non_ac,
            "tte_target" => $target_tte,
            "total_feed" => $target_total_feed,
            "Target_coaches" => $target_ac + $target_non_ac,
            "Target_coach_feedback_ac" => $target_coach_feedback_ac,
            "Target_coach_feedback_non_ac" => $target_coach_feedback_non_ac,
            "total_feedback_Target" => $target_coach_feedback_ac + $target_coach_feedback_non_ac + $target_tte,
        ],
        "achieved" => [
            "distinct_coach" => $achieved_distinct_coaches,
            "ac_achived_coaches" => $achieved_ac_coaches,
            "non_ac_achived_coaches" => $achieved_non_ac_coaches,
            "ac" => $achieved_ac,
            "non_ac" => $achieved_non_ac,
            "Achived_TTE" => $achieved_tte,
            "acheived_feedback" => $total_achieved,
            "acheived_coach" => $achieved_ac_coaches + $achieved_non_ac_coaches,
            "acheived_coach_feedback" => $achieved_ac_coaches + $achieved_non_ac_coaches + $achieved_tte
        ],
        "psi_sections" => $sections,
        "avg_psi" => $avg_psi
    ];
}

$combined_sections_for_psi = [];
foreach ($combined_psi_sections as $section) {
    if ($section["target_units"] > 0) {
        $combined_sections_for_psi[] = [
            "total" => $section["target_units"],
            "percent" => $section["divisor"] > 0
                ? round($section["percentage_sum"] / $section["divisor"], 2)
                : 0
        ];
    }
}
$report_totals["avg_psi"] = 0.0;
if ($combined_sections_for_psi !== []) {
    $report_totals["avg_psi"] = round(
        array_sum(array_map(
            static function ($section) {
                return (float) $section["percent"];
            },
            $combined_sections_for_psi
        )) / count($combined_sections_for_psi),
        2
    );
}

$psi_config_stmt->close();
$psi_stmt->close();
$stmt2->close();
$stmt->close();

$response["report_summary"] = $report_totals;
sendRoundWiseSummary($response);
