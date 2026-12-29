export interface ApexSeriesContext {
  seriesIndex: number;
}

/** Options used by the project chart adapters (bundled ApexCharts 7). */
export interface ApexRadialOptions {
  chart: {
    type: 'radialBar';
    height: number;
    fontFamily: string;
    background: string;
    foreColor: string;
    parentHeightOffset: number;
    sparkline?: { enabled: boolean };
    animations: { enabled: boolean };
    toolbar: { show: boolean };
  };
  series: number[];
  labels: string[];
  colors: string[];
  theme: { tokens: boolean };
  stroke: { lineCap: 'round' };
  fill: { type: 'solid' };
  plotOptions: {
    radialBar: {
      startAngle: number;
      endAngle: number;
      hollow: { size: string };
      track: { background: string; strokeWidth: string; margin: number };
      dataLabels: {
        show?: boolean;
        name: { fontSize: string; color: string; offsetY: number; formatter: () => string };
        value: {
          fontSize: string;
          fontWeight: number;
          color: string;
          offsetY: number;
          formatter: () => string;
        };
        total: {
          show: boolean;
          label: string;
          color: string;
          fontSize: string;
          fontWeight: number;
          formatter: () => string;
        };
      };
    };
  };
  legend: {
    show: boolean;
    showForSingleSeries: boolean;
    position: 'bottom';
    horizontalAlign: 'left';
    fontSize: string;
    offsetX: number;
    offsetY: number;
    markers: { size: number };
    formatter: (name: string, context: ApexSeriesContext) => string;
    onItemClick: { toggleDataSeries: boolean };
    onItemHover: { highlightDataSeries: boolean };
  };
  tooltip: {
    enabled: boolean;
    fillSeriesColor: boolean;
    custom: (context: ApexSeriesContext) => HTMLElement;
  };
}

export interface ApexDonutOptions {
  chart: Omit<ApexRadialOptions['chart'], 'type'> & { type: 'donut' };
  series: number[];
  labels: string[];
  colors: string[];
  theme: ApexRadialOptions['theme'];
  stroke: { width: number; colors: string[] };
  dataLabels: { enabled: boolean };
  plotOptions: {
    pie: {
      expandOnClick: boolean;
      donut: {
        size: string;
        labels: {
          show: boolean;
          name: { show: boolean; fontSize: string; color: string };
          value: {
            show: boolean;
            fontSize: string;
            fontWeight: number;
            color: string;
            formatter: () => string;
          };
          total: {
            show: boolean;
            showAlways: boolean;
            label: string;
            color: string;
            fontSize: string;
            formatter: () => string;
          };
        };
      };
    };
  };
  legend: ApexRadialOptions['legend'];
  tooltip: {
    enabled: boolean;
    fillSeriesColor: boolean;
    y: { formatter: (value: number, context: ApexSeriesContext) => string };
  };
}

export interface ApexGroupedBarOptions {
  chart: Omit<ApexRadialOptions['chart'], 'type'> & { type: 'bar'; stacked: false };
  series: { name: string; data: number[] }[];
  colors: string[];
  theme: ApexRadialOptions['theme'];
  plotOptions: { bar: { horizontal: false; columnWidth: string; borderRadius: number } };
  grid: { borderColor: string };
  stroke: { width: number };
  dataLabels: { enabled: boolean };
  xaxis: {
    categories: string[];
    labels: { rotate: number; rotateAlways: boolean; hideOverlappingLabels: boolean; trim: boolean };
  };
  yaxis: { min: number; labels: { formatter: (value: number) => string } };
  legend: { position: 'bottom'; horizontalAlign: 'left' };
  tooltip: {
    shared: boolean;
    intersect: boolean;
    y: {
      formatter: (value: number, context: ApexSeriesContext & { dataPointIndex: number }) => string;
    };
  };
}

export interface ApexSparklineOptions {
  chart: Omit<ApexRadialOptions['chart'], 'type'> & { type: 'line' | 'bar'; stacked?: boolean };
  series: { name: string; data: number[] }[];
  colors: string[];
  theme: ApexRadialOptions['theme'];
  stroke: { width: number; curve: 'straight' };
  dataLabels: { enabled: boolean };
  xaxis: { categories: string[] };
  yaxis: { min: number };
  plotOptions?: { bar: { columnWidth: string; borderRadius: number } };
  tooltip: { y: { formatter: (value: number) => string } };
}

export interface ApexPieOptions {
  chart: Omit<ApexRadialOptions['chart'], 'type'> & { type: 'pie' };
  series: number[];
  labels: string[];
  colors: string[];
  theme: ApexRadialOptions['theme'];
  stroke: { width: number; colors: string[] };
  dataLabels: { enabled: boolean };
  plotOptions: { pie: { expandOnClick: boolean } };
  legend: { show: boolean };
  tooltip: {
    shared: boolean;
    intersect: boolean;
    fillSeriesColor: boolean;
    custom: (context: ApexSeriesContext) => HTMLElement | '';
  };
}

export type ApexChartOptions = ApexRadialOptions | ApexDonutOptions | ApexGroupedBarOptions | ApexSparklineOptions | ApexPieOptions;

export interface ApexChartInstance {
  render(): Promise<void>;
  updateOptions(options: ApexChartOptions, redrawPaths?: boolean, animate?: boolean): Promise<void>;
  destroy(): void;
}

export interface ApexChartConstructor {
  new (element: HTMLElement, options: ApexChartOptions): ApexChartInstance;
}

declare global {
  interface Window {
    ApexCharts?: ApexChartConstructor;
  }
}
