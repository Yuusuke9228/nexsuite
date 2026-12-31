#include <algorithm>
#include <cmath>
#include <cstdlib>
#include <iomanip>
#include <iostream>
#include <string>
#include <vector>

#include <opencv2/imgcodecs.hpp>
#include <opencv2/imgproc.hpp>
#include <opencv2/opencv.hpp>

namespace {

struct FrameMetric {
    double brightness = 0.0;
    double variance = 0.0;
    double edge_density = 0.0;
    double global_delta = 0.0;
    double text_region_score = 0.0;
    double ui_block_score = 0.0;
    bool ok = false;
    cv::Mat gray_small;
};

double clamp01(double value) {
    return std::max(0.0, std::min(1.0, value));
}

cv::Mat resizeForAnalysis(const cv::Mat& source) {
    constexpr int kTargetWidth = 960;
    if (source.empty()) {
        return source;
    }
    if (source.cols <= kTargetWidth) {
        return source.clone();
    }
    const double scale = static_cast<double>(kTargetWidth) / static_cast<double>(source.cols);
    cv::Mat resized;
    cv::resize(source, resized, cv::Size(), scale, scale, cv::INTER_AREA);
    return resized;
}

double computeTextRegionScore(const cv::Mat& gray) {
    cv::Mat blackhat;
    cv::morphologyEx(
        gray,
        blackhat,
        cv::MORPH_BLACKHAT,
        cv::getStructuringElement(cv::MORPH_RECT, cv::Size(21, 7))
    );

    cv::Mat grad_x;
    cv::Sobel(blackhat, grad_x, CV_32F, 1, 0, 3);
    grad_x = cv::abs(grad_x);

    double min_value = 0.0;
    double max_value = 0.0;
    cv::minMaxLoc(grad_x, &min_value, &max_value);
    if (max_value <= 0.0) {
        return 0.0;
    }

    cv::Mat scaled;
    grad_x.convertTo(scaled, CV_8U, 255.0 / max_value);
    cv::Mat closed;
    cv::morphologyEx(
        scaled,
        closed,
        cv::MORPH_CLOSE,
        cv::getStructuringElement(cv::MORPH_RECT, cv::Size(17, 3))
    );

    cv::Mat thresh;
    cv::threshold(closed, thresh, 0, 255, cv::THRESH_BINARY | cv::THRESH_OTSU);
    cv::morphologyEx(
        thresh,
        thresh,
        cv::MORPH_OPEN,
        cv::getStructuringElement(cv::MORPH_RECT, cv::Size(3, 3))
    );

    std::vector<std::vector<cv::Point>> contours;
    cv::findContours(thresh, contours, cv::RETR_EXTERNAL, cv::CHAIN_APPROX_SIMPLE);

    const double frame_area = static_cast<double>(gray.cols * gray.rows);
    double covered_area = 0.0;
    for (const auto& contour : contours) {
        const cv::Rect rect = cv::boundingRect(contour);
        const double area = static_cast<double>(rect.area());
        if (rect.width < 18 || rect.height < 8) {
            continue;
        }
        if (rect.width < rect.height) {
            continue;
        }
        if (area > frame_area * 0.20) {
            continue;
        }
        covered_area += area;
    }

    return clamp01((covered_area / std::max(1.0, frame_area)) * 8.0);
}

double computeUiBlockScore(const cv::Mat& gray) {
    cv::Mat edges;
    cv::Canny(gray, edges, 70, 180);
    cv::dilate(
        edges,
        edges,
        cv::getStructuringElement(cv::MORPH_RECT, cv::Size(3, 3)),
        cv::Point(-1, -1),
        1
    );

    std::vector<std::vector<cv::Point>> contours;
    cv::findContours(edges, contours, cv::RETR_EXTERNAL, cv::CHAIN_APPROX_SIMPLE);

    const double frame_area = static_cast<double>(gray.cols * gray.rows);
    double block_area = 0.0;
    int block_count = 0;

    for (const auto& contour : contours) {
        const double perimeter = cv::arcLength(contour, true);
        if (perimeter <= 0.0) {
            continue;
        }

        std::vector<cv::Point> polygon;
        cv::approxPolyDP(contour, polygon, 0.02 * perimeter, true);
        if (polygon.size() < 4 || polygon.size() > 8) {
            continue;
        }

        const cv::Rect rect = cv::boundingRect(polygon);
        const double area = static_cast<double>(rect.area());
        if (area < frame_area * 0.0015 || area > frame_area * 0.45) {
            continue;
        }

        const double aspect = static_cast<double>(std::max(rect.width, rect.height))
            / static_cast<double>(std::max(1, std::min(rect.width, rect.height)));
        if (aspect < 1.2 || aspect > 20.0) {
            continue;
        }

        block_area += area;
        block_count += 1;
    }

    const double density = (block_area / std::max(1.0, frame_area)) * 2.8;
    const double block_bonus = std::min(0.35, static_cast<double>(block_count) / 42.0);
    return clamp01(density + block_bonus);
}

FrameMetric analyzeFrame(const std::string& path) {
    FrameMetric metric;

    cv::Mat color = cv::imread(path, cv::IMREAD_COLOR);
    if (color.empty()) {
        return metric;
    }

    color = resizeForAnalysis(color);

    cv::Mat gray;
    cv::cvtColor(color, gray, cv::COLOR_BGR2GRAY);

    cv::Scalar mean;
    cv::Scalar stddev;
    cv::meanStdDev(gray, mean, stddev);
    metric.brightness = clamp01(mean[0] / 255.0);
    metric.variance = clamp01((stddev[0] * stddev[0]) / (128.0 * 128.0));

    cv::Mat edges;
    cv::Canny(gray, edges, 70, 180);
    metric.edge_density = clamp01(
        static_cast<double>(cv::countNonZero(edges))
        / std::max(1.0, static_cast<double>(gray.cols * gray.rows))
        * 4.5
    );

    metric.text_region_score = computeTextRegionScore(gray);
    metric.ui_block_score = computeUiBlockScore(gray);

    cv::resize(gray, metric.gray_small, cv::Size(320, 180), 0, 0, cv::INTER_AREA);
    metric.ok = true;
    return metric;
}

double computeBlockActivity(const cv::Mat& diff) {
    constexpr int kCols = 8;
    constexpr int kRows = 6;

    const int block_w = std::max(1, diff.cols / kCols);
    const int block_h = std::max(1, diff.rows / kRows);
    int hot_blocks = 0;
    int total_blocks = 0;

    for (int by = 0; by < kRows; ++by) {
        for (int bx = 0; bx < kCols; ++bx) {
            const int x1 = bx * block_w;
            const int y1 = by * block_h;
            const int x2 = (bx == kCols - 1) ? diff.cols : std::min(diff.cols, x1 + block_w);
            const int y2 = (by == kRows - 1) ? diff.rows : std::min(diff.rows, y1 + block_h);
            if (x2 <= x1 || y2 <= y1) {
                continue;
            }
            const cv::Mat block = diff(cv::Rect(x1, y1, x2 - x1, y2 - y1));
            const double block_mean = cv::mean(block)[0];
            total_blocks += 1;
            if (block_mean >= 11.0) {
                hot_blocks += 1;
            }
        }
    }

    if (total_blocks <= 0) {
        return 0.0;
    }
    return clamp01(static_cast<double>(hot_blocks) / static_cast<double>(total_blocks));
}

double computeDelta(const FrameMetric& prev, const FrameMetric& current) {
    if (!prev.ok || !current.ok || prev.gray_small.empty() || current.gray_small.empty()) {
        return 0.0;
    }

    cv::Mat diff;
    cv::absdiff(prev.gray_small, current.gray_small, diff);
    const double global_abs = cv::mean(diff)[0] / 255.0;
    const double block_activity = computeBlockActivity(diff);
    const double ui_delta = std::abs(current.ui_block_score - prev.ui_block_score);
    const double text_delta = std::abs(current.text_region_score - prev.text_region_score);
    const double brightness_delta = std::abs(current.brightness - prev.brightness);
    const double variance_delta = std::abs(current.variance - prev.variance);

    return clamp01(
        (global_abs * 0.44)
        + (block_activity * 0.26)
        + (ui_delta * 0.12)
        + (text_delta * 0.08)
        + (brightness_delta * 0.06)
        + (variance_delta * 0.04)
    );
}

}  // namespace

int main(int argc, char** argv) {
    std::string locale = "ja";
    const char* env_lang = std::getenv("APP_LANG");
    if (env_lang != nullptr) {
        std::string raw(env_lang);
        if (raw.rfind("en", 0) == 0) {
            locale = "en";
        }
    }

    int start_index = 1;
    if (argc > 2 && std::string(argv[1]) == "--lang") {
        std::string raw(argv[2]);
        if (raw.rfind("en", 0) == 0) {
            locale = "en";
        } else {
            locale = "ja";
        }
        start_index = 3;
    }

    if (argc <= start_index) {
        std::cerr << (locale == "en"
            ? "usage: video_motion_analyzer <frame_path...>\n"
            : "usage: video_motion_analyzer <frame_path...>\n");
        return 2;
    }

    std::vector<FrameMetric> metrics;
    metrics.reserve(static_cast<size_t>(argc - start_index));

    for (int i = start_index; i < argc; ++i) {
        metrics.emplace_back(analyzeFrame(argv[i]));
    }

    for (size_t i = 0; i < metrics.size(); ++i) {
        if (i == 0) {
            metrics[i].global_delta = 0.0;
            continue;
        }
        metrics[i].global_delta = computeDelta(metrics[i - 1], metrics[i]);
    }

    std::cout << std::fixed << std::setprecision(6);
    for (size_t i = 0; i < metrics.size(); ++i) {
        const FrameMetric& metric = metrics[i];
        std::cout << i << '\t'
                  << metric.brightness << '\t'
                  << metric.edge_density << '\t'
                  << metric.global_delta << '\t'
                  << metric.text_region_score << '\t'
                  << metric.ui_block_score << '\t'
                  << (metric.ok ? 1 : 0) << '\n';
    }

    return 0;
}
