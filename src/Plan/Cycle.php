<?php

namespace NilTask\Plan;

/**
 * 计划周期
 *
 * JSON 结构（每个键均可省略，值支持数字或数字数组）：
 * - week      ：每周第几天（ISO-8601，1=周一 ... 7=周日），如 {"week":1}
 *               数组表示多个星期，如 {"week":[1,3,5]}
 * - day       ：每隔几天执行一次（正整数，以固定基准日取模），如 {"day":2}
 * - month     ：每月第几天（1-31），如 {"month":15}，31 仅在存在 31 天的月份生效
 * - month_end ：当月倒数第几天（1=当月最后一天，1-31），如 {"month_end":1}
 *               各月天数不同，用于表达「每月最后一天」等；可数组，如 {"month_end":[1,2]}
 * - day_offset：[间隔, 偏移]，每隔 N 天偏移 M 天（间隔正整数，0 ≤ 偏移 < 间隔）
 *               如 {"day_offset":[3,1]}；多组用数组 {"day_offset":[[3,0],[3,1]]}
 *               {"day_offset":[3,0]} 等价于 {"day":3}
 * - day_windows：日内时间窗列表，用于同一天内按固定间隔重复执行
 *               每项为 {"begin":"HH:MM","end":"HH:MM","period":分钟数}，
 *               从 begin 起每 period 分钟生成一个执行时刻，直到不超过 end。
 *               如 {"day_windows":[{"begin":"09:20","end":"22:39","period":60}]}
 *               多个时间窗可并列，重复时刻自动去重。
 *
 * 日期维度（week/day/month/month_end/day_offset）之间为「或」关系：任一命中即创建当日任务；
 * 周期为空（{} 或未设置）时每天都执行。
 * day_windows 不参与日期判断，仅在该日命中后额外增加当日执行时刻；runtime 始终保留并共同生效。
 * day_windows 必须依赖日期维度生效：只配置 day_windows 而无任何日期维度时不会触发。
 */
final class Cycle
{
    /**
     * day（间隔天数）取模计算所用的固定基准日
     * 保证「每隔 N 天」与计划创建时间无关、结果确定可预测
     */
    public const string INTERVAL_BASE_DATE = '1970-01-01';

    /**
     * 计算日期序号：距固定基准日的天数
     *
     * 用作任务的 doid：同一日期返回相同值、相邻日期恰差 1，
     * 使每天的当日任务为独立记录、互不阻塞，同日重复创建仍可去重。
     *
     * @param \DateTimeInterface $date 目标日期（取日期部分）
     */
    public static function dayOrdinal(\DateTimeInterface $date): int
    {
        $timezone = $date->getTimezone();
        $base = \DateTimeImmutable::createFromFormat('Y-m-d', self::INTERVAL_BASE_DATE, $timezone);
        $day = \DateTimeImmutable::createFromFormat('Y-m-d', $date->format('Y-m-d'), $timezone);

        return (int) $base->diff($day)->format('%a');
    }

    /**
     * 计算「日内分钟槽」序号，用作同一天内多次执行任务的 doid
     *
     * = 日期序号 * 1440 + 当天分钟数（0-1439），保证：
     * - 同一天不同时刻互不相同（互不阻塞，各自独立入队）；
     * - 同一时刻重复扫描得到相同值（幂等去重）；
     * - 取值远大于 dayOrdinal，实际使用日期范围内两类计划互不干扰。
     *
     * @param \DateTimeInterface $date 目标时刻
     */
    public static function slotOrdinal(\DateTimeInterface $date): int
    {
        return self::dayOrdinal($date) * 1440
            + (int) $date->format('G') * 60
            + (int) $date->format('i');
    }

    /**
     * @param int[]   $week      命中的星期（1-7）
     * @param int[]   $day       间隔天数
     * @param int[]   $month     命中的月内日期（1-31）
     * @param int[]   $monthEnd  命中的月末倒数日期（1-31）
     * @param int[][] $dayOffset [间隔, 偏移] 对列表
     * @param array<int,array{begin:string,end:string,period:int}> $dayWindows 日内时间窗
     */
    private function __construct(
        public readonly array $week,
        public readonly array $day,
        public readonly array $month,
        public readonly array $monthEnd,
        public readonly array $dayOffset,
        public readonly array $dayWindows
    ) {
    }

    /**
     * 从数组构造周期
     *
     * @param array<string,mixed> $cycle
     * @throws \InvalidArgumentException 当任一数值超出允许范围时抛出
     */
    public static function fromArray(array $cycle): self
    {
        return new self(
            self::normalize($cycle['week'] ?? null, 1, 7),
            self::normalize($cycle['day'] ?? null, 1, null),
            self::normalize($cycle['month'] ?? null, 1, 31),
            self::normalize($cycle['month_end'] ?? null, 1, 31),
            self::normalizeDayOffset($cycle['day_offset'] ?? null),
            self::normalizeDayWindows($cycle['day_windows'] ?? null)
        );
    }

    /**
     * 归一化单个维度：标量转数组、去重并校验范围
     *
     * @param mixed $value 原始值
     * @param int $min 最小值
     * @param int|null $max 最大值（null 表示不设上限）
     * @return int[]
     */
    private static function normalize(mixed $value, int $min, ?int $max): array
    {
        if (null === $value || [] === $value || '' === $value) {
            return [];
        }

        if (!is_array($value)) {
            $value = [$value];
        }

        $list = [];

        foreach ($value as $item) {
            $number = (int) $item;

            if ($number < $min || (null !== $max && $number > $max)) {
                $range = null === $max ? (string) $min . '+' : $min . '-' . $max;

                throw new \InvalidArgumentException(\sprintf(
                    'cycle value %s is out of range (%s)',
                    (string) $item,
                    $range
                ));
            }

            $list[$number] = $number;
        }

        return array_values($list);
    }

    /**
     * 归一化 day_offset：接受单个 [间隔, 偏移] 或多组对
     *
     * @param mixed $value 原始值
     * @return int[][] 去重后的 [间隔, 偏移] 对列表
     * @throws \InvalidArgumentException 当格式或取值非法时抛出
     */
    private static function normalizeDayOffset(mixed $value): array
    {
        if (null === $value || [] === $value || '' === $value) {
            return [];
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException('day_offset must be [interval, offset] pair(s)');
        }

        // 恰好 2 个非数组元素视为单个对：[3,1]
        if (2 === count($value) && !is_array($value[0] ?? null) && !is_array($value[1] ?? null)) {
            $value = [$value];
        }

        $list = [];

        foreach ($value as $pair) {
            if (!is_array($pair) || 2 !== count($pair)) {
                throw new \InvalidArgumentException('day_offset pair must be [interval, offset]');
            }

            $interval = (int) $pair[0];
            $offset = (int) $pair[1];

            if ($interval < 1) {
                throw new \InvalidArgumentException('day_offset interval must be a positive integer');
            }

            if ($offset < 0 || $offset >= $interval) {
                throw new \InvalidArgumentException(\sprintf(
                    'day_offset offset must satisfy 0 <= offset < interval (got interval=%d, offset=%d)',
                    $interval,
                    $offset
                ));
            }

            $list[$interval . ':' . $offset] = [$interval, $offset];
        }

        return array_values($list);
    }

    /**
     * 归一化 day_windows：接受单个窗口对象或多个窗口的列表
     *
     * @param mixed $value 原始值
     * @return array<int,array{begin:string,end:string,period:int}> 去重后的窗口列表
     * @throws \InvalidArgumentException 当格式或取值非法时抛出
     */
    private static function normalizeDayWindows(mixed $value): array
    {
        if (null === $value || [] === $value || '' === $value) {
            return [];
        }

        if (!is_array($value)) {
            throw new \InvalidArgumentException('day_windows must be {begin, end, period} or a list of them');
        }

        // 单个窗口对象自动包装成列表
        if (isset($value['begin']) || isset($value['end']) || isset($value['period'])) {
            $value = [$value];
        }

        $list = [];

        foreach ($value as $window) {
            if (!is_array($window)) {
                throw new \InvalidArgumentException('day_windows item must be {begin, end, period}');
            }

            $begin = self::parseClock($window['begin'] ?? null, 'begin');
            $end = self::parseClock($window['end'] ?? null, 'end');

            if ($end < $begin) {
                throw new \InvalidArgumentException(\sprintf(
                    'day_windows end (%s) must not be earlier than begin (%s)',
                    self::formatClock($end),
                    self::formatClock($begin)
                ));
            }

            $period = (int) ($window['period'] ?? 0);

            if ($period < 1) {
                throw new \InvalidArgumentException('day_windows period must be a positive integer (minutes)');
            }

            $list[$begin . '-' . $end . '-' . $period] = [
                'begin' => self::formatClock($begin),
                'end' => self::formatClock($end),
                'period' => $period
            ];
        }

        return array_values($list);
    }

    /**
     * 解析 HH:MM 为当天分钟数（0-1439）
     *
     * @param mixed $value 原始值
     * @param string $field 字段名（用于错误信息）
     * @throws \InvalidArgumentException
     */
    private static function parseClock(mixed $value, string $field): int
    {
        if (!is_string($value) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) {
            throw new \InvalidArgumentException(\sprintf(
                'day_windows %s "%s" must be HH:MM between 00:00 and 23:59',
                $field,
                is_scalar($value) ? (string) $value : \gettype($value)
            ));
        }

        return self::minutesOfDay($value);
    }

    /**
     * HH:MM 转当天分钟数
     */
    private static function minutesOfDay(string $clock): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $clock));

        return $hour * 60 + $minute;
    }

    /**
     * 当天分钟数转 HH:MM
     */
    private static function formatClock(int $minutes): string
    {
        return \sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * 转回可 JSON 序列化的数组（自动剔除空维度）
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $data = [
            'week' => $this->week,
            'day' => $this->day,
            'month' => $this->month,
            'month_end' => $this->monthEnd,
            'day_offset' => $this->dayOffset,
            'day_windows' => $this->dayWindows
        ];

        return array_filter($data, fn(array $v) => [] !== $v);
    }

    /**
     * 是否为空周期（完全未设置任何维度，每天执行）
     */
    public function isEmpty(): bool
    {
        return !$this->hasDateDimension() && [] === $this->dayWindows;
    }

    /**
     * 是否存在日期维度（day_windows 只决定当日时刻，不算日期维度）
     */
    private function hasDateDimension(): bool
    {
        return [] !== $this->week
            || [] !== $this->day
            || [] !== $this->month
            || [] !== $this->monthEnd
            || [] !== $this->dayOffset;
    }

    /**
     * 计算指定日期内的全部执行时刻（升序、按分钟去重）
     *
     * 从每个时间窗的 begin 起按 period 分钟递增，生成不超过 end 的时刻；
     * 多个时间窗产生的相同时刻会合并。未配置 day_windows 时返回空数组。
     *
     * @param \DateTimeInterface $date 目标日期（时刻部分被忽略）
     * @return \DateTimeImmutable[]
     */
    public function timesForDate(\DateTimeInterface $date): array
    {
        if ([] === $this->dayWindows) {
            return [];
        }

        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);
        $times = [];

        foreach ($this->dayWindows as $window) {
            $from = self::minutesOfDay($window['begin']);
            $to = self::minutesOfDay($window['end']);
            $step = $window['period'];

            for ($minutes = $from; $minutes <= $to; $minutes += $step) {
                $times[$minutes] = $day->setTime(intdiv($minutes, 60), $minutes % 60);
            }
        }

        ksort($times);

        return array_values($times);
    }

    /**
     * 判断给定日期是否命中周期（只看日期维度，day_windows 不参与）
     *
     * day_windows 只是当日时刻的生成规则，必须依赖日期维度生效：
     * 仅配置 day_windows 而未配置任何日期维度时，不命中（不触发）。
     *
     * @param \DateTimeInterface $date 目标日期
     */
    public function matches(\DateTimeInterface $date): bool
    {
        if (!$this->hasDateDimension()) {
            // 无日期维度：普通周期表示每天执行；仅有 day_windows 则不触发
            return [] === $this->dayWindows;
        }

        // 每周第几天（N：1=周一 ... 7=周日）
        $weekday = (int) $date->format('N');

        foreach ($this->week as $week) {
            if ($week === $weekday) {
                return true;
            }
        }

        // 每月第几天 / 当月倒数第几天
        $dayOfMonth = (int) $date->format('j');
        $daysInMonth = (int) $date->format('t');

        foreach ($this->month as $month) {
            if ($month === $dayOfMonth) {
                return true;
            }
        }

        foreach ($this->monthEnd as $fromEnd) {
            if ($dayOfMonth === $daysInMonth - $fromEnd + 1) {
                return true;
            }
        }

        // 每隔几天 / 带偏移的间隔：距基准日天数对间隔取模
        if ([] !== $this->day || [] !== $this->dayOffset) {
            $days = self::dayOrdinal($date);

            foreach ($this->day as $interval) {
                if (0 === $days % $interval) {
                    return true;
                }
            }

            foreach ($this->dayOffset as [$interval, $offset]) {
                if (0 === (($days - $offset) % $interval)) {
                    return true;
                }
            }
        }

        return false;
    }
}
