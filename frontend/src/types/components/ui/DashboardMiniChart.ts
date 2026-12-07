interface DashboardChartSeries {
  name: string;
  color: 'azure' | 'blue' | 'indigo';
  data: number[];
}

export type DashboardMiniChartData =
  | { type: 'gauge'; series: { label: string; fraction: number | null; color: string }[] }
  | { type: 'pie'; series: { label: string; value: number; color: string }[] }
  | {
      type: 'bar';
      labels: string[];
      series: DashboardChartSeries[];
      currency?: boolean;
    };

export interface DashboardMiniChartProps {
  chart: DashboardMiniChartData;
}
